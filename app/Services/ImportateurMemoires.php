<?php

namespace App\Services;

use App\Models\AnneeAcademique;
use App\Models\Filiere;
use App\Models\Memoire;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Importe un manifeste de mémoires (CSV) et, si demandé, copie les PDF
 * dans le stockage privé et génère les pages de garde.
 *
 * Le manifeste réel est ignoré par Git : aucune donnée personnelle ni PDF
 * ne doit être versionné.
 */
class ImportateurMemoires
{
    public function __construct(
        private readonly CouvertureService $couvertures,
        private readonly ValidateurPdfMemoire $validateurPdf,
    ) {}

    /**
     * @return array<int, array<string, string>>
     */
    public function lignes(string $manifeste): array
    {
        if (! is_file($manifeste)) {
            return [];
        }

        $contenu = file_get_contents($manifeste);

        if ($contenu === false) {
            return [];
        }

        $contenu = preg_replace('/^\xEF\xBB\xBF/', '', $contenu) ?? $contenu;
        $premiereLigne = strtok($contenu, "\r\n") ?: '';
        $separateur = substr_count($premiereLigne, ';') >= substr_count($premiereLigne, ',') ? ';' : ',';

        $flux = fopen('php://temp', 'r+');
        fwrite($flux, $contenu);
        rewind($flux);

        $entetes = fgetcsv($flux, null, $separateur);
        $lignes = [];

        if ($entetes === false) {
            fclose($flux);

            return [];
        }

        $entetes = array_map(fn ($entete) => mb_strtolower(trim((string) $entete)), $entetes);

        while (($valeurs = fgetcsv($flux, null, $separateur)) !== false) {
            if ($valeurs === [null] || trim(implode('', $valeurs)) === '') {
                continue;
            }

            $ligne = [];

            foreach ($entetes as $index => $entete) {
                $ligne[$entete] = trim((string) ($valeurs[$index] ?? ''));
            }

            $lignes[] = $ligne;
        }

        fclose($flux);

        return $lignes;
    }

    /**
     * @return array{crees: int, mis_a_jour: int, fichiers: int, couvertures: int, erreurs: array<int, string>}
     */
    public function importer(
        string $manifeste,
        ?string $dossierSource = null,
        bool $simulation = false,
        bool $copierFichiers = true,
        bool $genererCouvertures = true,
    ): array {
        $resultat = [
            'crees' => 0,
            'mis_a_jour' => 0,
            'fichiers' => 0,
            'couvertures' => 0,
            'erreurs' => [],
        ];

        $lignes = $this->lignes($manifeste);

        if ($lignes === []) {
            $resultat['erreurs'][] = 'Le manifeste est vide ou introuvable : '.$manifeste;

            return $resultat;
        }

        $fichiersSource = $dossierSource !== null && is_dir($dossierSource)
            ? $this->indexerFichiers($dossierSource)
            : [];
        $cotesManifeste = [];
        $clesComposees = [];
        $clesSansCote = [];
        $cotesTraitees = [];

        foreach ($lignes as $index => $ligne) {
            $titre = trim($ligne['titre'] ?? '');

            if ($titre === '') {
                $resultat['erreurs'][] = 'Ligne '.($index + 2).': titre manquant.';

                continue;
            }

            $filiereCode = mb_strtoupper(trim($ligne['filiere'] ?? ''));
            $anneeLibelle = trim($ligne['annee'] ?? '');

            $filiere = Filiere::query()
                ->where('code', $filiereCode)
                ->orWhere('nom', $ligne['filiere'] ?? '')
                ->first();

            $annee = AnneeAcademique::where('libelle', $anneeLibelle)->first();

            if ($filiere === null || $annee === null) {
                $resultat['erreurs'][] = "Ligne ".($index + 2).": filière ou année inconnue ({$filiereCode} / {$anneeLibelle}).";

                continue;
            }

            $coteSaisie = trim($ligne['cote'] ?? '');
            $nomFichier = trim($ligne['fichier'] ?? '');
            $pdfSource = null;

            if ($nomFichier !== '' && $dossierSource !== null) {
                $pdfSource = $this->trouverFichier($dossierSource, $nomFichier, $fichiersSource);
            }

            if (! $copierFichiers || $pdfSource === null || ! is_readable($pdfSource)
                || strtolower(pathinfo($pdfSource, PATHINFO_EXTENSION)) !== 'pdf') {
                $resultat['erreurs'][] = 'Ligne '.($index + 2).": PDF absent ou inutilisable pour « {$titre} »; notice ignorée.";

                continue;
            }

            $erreurPdf = $this->validateurPdf->erreur($pdfSource);

            if ($erreurPdf !== null) {
                $resultat['erreurs'][] = 'Ligne '.($index + 2).": PDF invalide ou non analysable pour « {$titre} »: {$erreurPdf}";

                continue;
            }

            try {
                $dateSoutenance = $this->date($ligne['date_soutenance'] ?? null);
                $dateEmbargo = $this->date($ligne['date_embargo'] ?? null);
            } catch (InvalidArgumentException $exception) {
                $resultat['erreurs'][] = 'Ligne '.($index + 2).': '.$exception->getMessage();

                continue;
            }

            $confidentialiteBrute = mb_strtolower(trim($ligne['confidentialite'] ?? ''));
            if ($confidentialiteBrute === '') {
                $confidentialite = 'restreint';
            } elseif (in_array($confidentialiteBrute, ['public', 'interne', 'restreint'], true)) {
                $confidentialite = $confidentialiteBrute;
            } else {
                $resultat['erreurs'][] = 'Ligne '.($index + 2).": confidentialité invalide (« {$confidentialiteBrute} »).";

                continue;
            }

            $telechargementBrut = mb_strtolower(trim($ligne['telechargement_autorise'] ?? ''));
            $telechargement = match ($telechargementBrut) {
                '1', 'oui', 'yes', 'true' => true,
                '0', 'non', 'no', 'false', '' => false,
                default => null,
            };

            if ($telechargement === null) {
                $resultat['erreurs'][] = 'Ligne '.($index + 2).": valeur de téléchargement invalide (« {$telechargementBrut} »).";

                continue;
            }

            $cleComposee = 'notice:'.mb_strtolower($titre).'|'.$filiere->id.'|'.$annee->id;
            $cleCote = $coteSaisie !== '' ? 'cote:'.mb_strtolower($coteSaisie) : null;

            $doublonManifeste = $cleCote !== null
                ? isset($cotesManifeste[$cleCote]) || isset($clesSansCote[$cleComposee])
                : isset($clesComposees[$cleComposee]);

            if ($doublonManifeste) {
                $resultat['erreurs'][] = 'Ligne '.($index + 2).': notice en doublon dans le manifeste (cote ou titre/filière/année).';

                continue;
            }

            $clesComposees[$cleComposee] = true;
            if ($cleCote !== null) {
                $cotesManifeste[$cleCote] = true;
            } else {
                $clesSansCote[$cleComposee] = true;
            }

            $matricule = trim($ligne['matricule'] ?? '');
            $etudiant = $matricule !== '' ? User::where('matricule', $matricule)->first() : null;

            $donnees = [
                'titre' => $titre,
                'resume' => ($ligne['resume'] ?? '') !== '' ? $ligne['resume'] : null,
                'mots_cles' => ($ligne['mots_cles'] ?? '') !== '' ? $ligne['mots_cles'] : null,
                'statut' => 'valide',
                'confidentialite' => $confidentialite,
                'telechargement_autorise' => $telechargement,
                'date_embargo' => $dateEmbargo,
                'etudiant_id' => $etudiant?->id,
                'auteur_nom' => ($ligne['auteur'] ?? '') !== '' ? $ligne['auteur'] : null,
                'type_diplome' => ($ligne['type_diplome'] ?? '') !== '' ? $ligne['type_diplome'] : 'Licence',
                'date_soutenance' => $dateSoutenance,
                'filiere_id' => $filiere->id,
                'annee_id' => $annee->id,
                'admin_depose' => true,
                'date_depot' => $dateSoutenance?->copy()->setTime(10, 0) ?? now(),
            ];

            $hash = hash_file('sha256', $pdfSource);

            if ($hash === false) {
                $resultat['erreurs'][] = 'Ligne '.($index + 2).": impossible de calculer l'empreinte du PDF « {$titre} ».";

                continue;
            }

            $noticeParCote = $coteSaisie !== ''
                ? Memoire::where('cote', $coteSaisie)->get()
                : collect();
            $noticeParCleComposee = Memoire::query()
                ->where('titre', $titre)
                ->where('filiere_id', $filiere->id)
                ->where('annee_id', $annee->id)
                ->get();

            if ($noticeParCote->count() > 1) {
                $resultat['erreurs'][] = 'Ligne '.($index + 2).": plusieurs notices correspondent à « {$titre} »; mise à jour ambiguë.";

                continue;
            }

            if ($coteSaisie !== '' && $noticeParCote->isEmpty()) {
                $noticeCible = $noticeParCleComposee->filter(
                    fn (Memoire $notice) => (! isset($cotesTraitees[$notice->id])
                        || $cotesTraitees[$notice->id] === $coteSaisie)
                        && ($notice->cote === null
                            || $this->estCoteGeneree($notice->cote, $filiere->code, $annee->libelle))
                );
            } else {
                $noticeCible = $coteSaisie !== '' ? $noticeParCote : $noticeParCleComposee;
            }

            if ($noticeCible->count() > 1) {
                $resultat['erreurs'][] = 'Ligne '.($index + 2).": plusieurs notices correspondent à « {$titre} »; mise à jour ambiguë.";

                continue;
            }

            $memoire = $noticeCible->first();

            if (Memoire::where('fichier_hash', $hash)->when($memoire !== null, fn ($query) => $query->whereKeyNot($memoire->id))->exists()) {
                $resultat['erreurs'][] = 'Ligne '.($index + 2).": ce PDF est déjà associé à un autre mémoire (« {$titre} »).";

                continue;
            }

            if ($coteSaisie !== '' && Memoire::where('cote', $coteSaisie)
                ->when($memoire !== null, fn ($query) => $query->whereKeyNot($memoire->id))
                ->exists()) {
                $resultat['erreurs'][] = 'Ligne '.($index + 2).": la cote « {$coteSaisie} » est déjà attribuée à une autre notice.";

                continue;
            }

            $creation = $memoire === null;

            if ($simulation) {
                $creation ? $resultat['crees']++ : $resultat['mis_a_jour']++;
                if ($memoire !== null && $coteSaisie !== '') {
                    $cotesTraitees[$memoire->id] = $coteSaisie;
                }

                continue;
            }

            try {
                $memoire = DB::transaction(function () use ($memoire, $donnees, $titre, $filiere, $annee, $index, $coteSaisie, $pdfSource, $hash): Memoire {
                    $memoire ??= new Memoire;
                    $memoire->fill($donnees);
                    if ($coteSaisie !== '') {
                        $memoire->cote = $coteSaisie;
                    } elseif (! $memoire->exists) {
                        $memoire->cote = $this->coteLibre($filiere->code, $annee->libelle, $index + 1);
                    }
                    $memoire->fichier_pdf = 'memoires/'.$memoire->id.'/'.$this->slug($titre).'.pdf';
                    $memoire->save();

                    $destination = 'memoires/'.$memoire->id.'/'.$this->slug($titre).'.pdf';
                    $memoire->fichier_pdf = $destination;
                    $memoire->save();

                    $flux = fopen($pdfSource, 'rb');

                    if ($flux === false) {
                        throw new \RuntimeException('Impossible d’ouvrir le PDF source.');
                    }

                    try {
                        $copieReussie = Storage::disk('local')->put($destination, $flux);
                    } finally {
                        fclose($flux);
                    }

                    if (! $copieReussie) {
                        throw new \RuntimeException('Impossible de copier le PDF vers le stockage privé.');
                    }

                    $memoire->forceFill([
                        'fichier_hash' => $hash,
                    ])->save();

                    return $memoire;
                });
            } catch (\RuntimeException $exception) {
                $resultat['erreurs'][] = 'Ligne '.($index + 2).": {$exception->getMessage()}";

                continue;
            }

            $creation ? $resultat['crees']++ : $resultat['mis_a_jour']++;
            $resultat['fichiers']++;
            if ($coteSaisie !== '') {
                $cotesTraitees[$memoire->id] = $coteSaisie;
            }

            if ($genererCouvertures) {
                $page = $this->pageCouverture($ligne['couverture_page'] ?? '');

                $this->couvertures->generer(
                    $memoire,
                    $page === null ? null : ($pdfSource ?? Storage::disk('local')->path($memoire->fichier_pdf)),
                    $page ?? 0
                );
                $resultat['couvertures']++;
            }
        }

        return $resultat;
    }

    /**
     * @return array<string, string>
     */
    private function indexerFichiers(string $dossier): array
    {
        $index = [];

        foreach (scandir($dossier) ?: [] as $fichier) {
            if ($fichier === '.' || $fichier === '..') {
                continue;
            }

            $chemin = rtrim($dossier, '\\/').DIRECTORY_SEPARATOR.$fichier;

            if (is_file($chemin)) {
                $index[mb_strtolower($fichier)] = $chemin;
                $index[$this->cleFichier($fichier)] = $chemin;
            }
        }

        return $index;
    }

    /**
     * @param  array<string, string>  $index
     */
    private function trouverFichier(string $dossier, string $nom, array $index): ?string
    {
        $exact = rtrim($dossier, '\\/').DIRECTORY_SEPARATOR.$nom;

        if (is_file($exact)) {
            return $exact;
        }

        return $index[mb_strtolower($nom)] ?? $index[$this->cleFichier($nom)] ?? null;
    }

    private function cleFichier(string $nom): string
    {
        return Str::ascii(mb_strtolower($nom));
    }

    private function date(?string $valeur): ?\Illuminate\Support\Carbon
    {
        $valeur = trim((string) $valeur);

        if ($valeur === '') {
            return null;
        }

        foreach (['!Y-m-d', '!d/m/Y', '!d-m-Y'] as $format) {
            $date = \DateTimeImmutable::createFromFormat($format, $valeur);
            $erreurs = \DateTimeImmutable::getLastErrors();

            if ($date !== false && ($erreurs === false || ($erreurs['warning_count'] === 0 && $erreurs['error_count'] === 0))) {
                return \Illuminate\Support\Carbon::instance($date);
            }
        }

        throw new InvalidArgumentException("date invalide « {$valeur} » (formats acceptés : AAAA-MM-JJ, JJ/MM/AAAA ou JJ-MM-AAAA).");
    }

    private function pageCouverture(string $valeur): ?int
    {
        $valeur = mb_strtolower(trim($valeur));

        if ($valeur === 'placeholder' || $valeur === 'aucune') {
            return null;
        }

        if ($valeur === '') {
            return 0;
        }

        return max(0, (int) $valeur);
    }

    private function coteLibre(string $filiere, string $annee, int $index): string
    {
        $debut = Str::before($annee, '-');
        $anneeCote = $debut !== '' ? $debut : date('Y');
        $numero = max(1, $index);

        do {
            $cote = sprintf('%s-%s-%03d', $filiere, $anneeCote, $numero++);
        } while (Memoire::where('cote', $cote)->exists());

        return $cote;
    }

    private function estCoteGeneree(string $cote, string $filiere, string $annee): bool
    {
        $debut = Str::before($annee, '-');
        $anneeCote = $debut !== '' ? $debut : date('Y');

        return preg_match('/^'.preg_quote($filiere, '/').'-'.preg_quote($anneeCote, '/').'-\d{3,}$/i', $cote) === 1;
    }

    private function slug(string $titre): string
    {
        return Str::slug(Str::limit($titre, 80, '')) ?: 'memoire';
    }
}
