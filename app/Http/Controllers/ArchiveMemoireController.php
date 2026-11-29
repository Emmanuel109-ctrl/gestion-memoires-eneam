<?php

namespace App\Http\Controllers;

use App\Models\AnneeAcademique;
use App\Models\Filiere;
use App\Models\Memoire;
use App\Models\VersionMemoire;
use App\Services\CouvertureService;
use App\Services\ValidateurPdfMemoire;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

class ArchiveMemoireController extends Controller
{
    public function index(): View
    {
        return view('archives.index', [
            'archives' => Memoire::query()
                ->with(['filiere', 'annee'])
                ->where('admin_depose', true)
                ->orderByDesc('date_depot')
                ->paginate(15),
            'aNumeriser' => Memoire::where('admin_depose', true)
                ->whereNull('fichier_pdf')
                ->count(),
        ]);
    }

    public function create(): View
    {
        return view('archives.create', [
            'annees' => AnneeAcademique::orderByDesc('date_debut')->get(),
            'filieres' => Filiere::orderBy('nom')->get(),
        ]);
    }

    public function store(
        Request $request,
        ValidateurPdfMemoire $validateurPdf,
        CouvertureService $couvertures,
    ): RedirectResponse {
        $donnees = $request->validate([
            'titre' => ['required', 'string', 'max:255'],
            'auteur_nom' => ['nullable', 'string', 'max:255'],
            'resume' => ['nullable', 'string', 'max:10000'],
            'mots_cles' => ['nullable', 'string', 'max:1000'],
            'type_diplome' => ['nullable', 'string', 'max:50'],
            'filiere_id' => ['required', 'integer', 'exists:filieres,id'],
            'annee_id' => ['required', 'integer', 'exists:annees_academiques,id'],
            'date_soutenance' => ['nullable', 'date'],
            'date_embargo' => ['nullable', 'date'],
            'cote' => ['nullable', 'string', 'max:100'],
            'confidentialite' => ['required', Rule::in(['public', 'interne', 'restreint'])],
            'telechargement_autorise' => ['sometimes', 'boolean'],
            'droits_verifies' => ['accepted'],
            'fichier_pdf' => ['nullable', 'file', 'mimes:pdf', 'max:40960'],
        ]);

        $this->verifierDoublon($donnees);

        $fichier = $donnees['fichier_pdf'] ?? null;
        $hash = $fichier !== null ? $this->verifierPdf($fichier, $validateurPdf) : null;
        $chemin = $fichier?->storeAs('memoires/archives', Str::uuid().'.pdf', 'local');
        $telechargementAutorise = $request->boolean('telechargement_autorise');

        if ($fichier !== null && $chemin === false) {
            throw new RuntimeException('Le PDF de l’ancien mémoire n’a pas pu être enregistré.');
        }

        try {
            $memoire = DB::transaction(function () use ($donnees, $chemin, $hash, $telechargementAutorise): Memoire {
                $memoire = Memoire::create([
                    'titre' => $donnees['titre'],
                    'resume' => $donnees['resume'] ?? null,
                    'mots_cles' => $donnees['mots_cles'] ?? null,
                    'fichier_pdf' => $chemin,
                    'fichier_hash' => $hash,
                    'statut' => 'soumis',
                    'confidentialite' => $donnees['confidentialite'],
                    'telechargement_autorise' => $telechargementAutorise,
                    'date_embargo' => $donnees['date_embargo'] ?? null,
                    'auteur_nom' => $donnees['auteur_nom'] ?? null,
                    'type_diplome' => $donnees['type_diplome'] ?? null,
                    'date_soutenance' => $donnees['date_soutenance'] ?? null,
                    'cote' => $donnees['cote'] ?? null,
                    'filiere_id' => $donnees['filiere_id'],
                    'annee_id' => $donnees['annee_id'],
                    'admin_depose' => true,
                    'date_depot' => now(),
                ]);

                if ($chemin !== null) {
                    VersionMemoire::create([
                        'memoire_id' => $memoire->id,
                        'fichier_pdf' => $chemin,
                        'numero_version' => 1,
                    ]);
                }

                return $memoire;
            });
        } catch (Throwable $exception) {
            if ($chemin !== null) {
                Storage::disk('local')->delete($chemin);
            }

            throw $exception;
        }

        if ($chemin !== null) {
            $couvertures->generer($memoire, Storage::disk('local')->path($chemin));
        }

        return redirect()
            ->route('archives.index')
            ->with('success', $chemin === null
                ? 'La notice a été enregistrée dans la liste des mémoires à numériser.'
                : 'L’ancien mémoire a été ajouté à la file de vérification.');
    }

    public function edit(Memoire $memoire): View
    {
        $this->autoriserNumerisation($memoire);

        return view('archives.document', compact('memoire'));
    }

    public function joindrePdf(
        Request $request,
        Memoire $memoire,
        ValidateurPdfMemoire $validateurPdf,
        CouvertureService $couvertures,
    ): RedirectResponse {
        $this->autoriserNumerisation($memoire);

        $donnees = $request->validate([
            'fichier_pdf' => ['required', 'file', 'mimes:pdf', 'max:40960'],
            'droits_verifies' => ['accepted'],
        ]);

        $fichier = $donnees['fichier_pdf'];
        $hash = $this->verifierPdf($fichier, $validateurPdf, $memoire);
        $chemin = $fichier->storeAs('memoires/archives', Str::uuid().'.pdf', 'local');

        if ($chemin === false) {
            throw new RuntimeException('Le PDF numérisé n’a pas pu être enregistré.');
        }

        try {
            DB::transaction(function () use ($memoire, $chemin, $hash): void {
                $memoire = Memoire::query()->lockForUpdate()->findOrFail($memoire->id);
                $this->autoriserNumerisation($memoire);

                $memoire->update([
                    'fichier_pdf' => $chemin,
                    'fichier_hash' => $hash,
                ]);

                VersionMemoire::create([
                    'memoire_id' => $memoire->id,
                    'fichier_pdf' => $chemin,
                    'numero_version' => 1,
                ]);
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($chemin);

            throw $exception;
        }

        $memoire->refresh();
        $couvertures->generer($memoire, Storage::disk('local')->path($chemin));

        return redirect()
            ->route('validations.index')
            ->with('success', 'Le PDF est ajouté. Le mémoire est maintenant dans la file de vérification.');
    }

    /**
     * @param  array<string, mixed>  $donnees
     */
    private function verifierDoublon(array $donnees): void
    {
        $requete = Memoire::query();

        if (! empty($donnees['cote'])) {
            $requete->where('cote', $donnees['cote']);
        } else {
            $requete
                ->whereRaw('LOWER(titre) = ?', [mb_strtolower($donnees['titre'])])
                ->where('filiere_id', $donnees['filiere_id'])
                ->where('annee_id', $donnees['annee_id']);
        }

        if ($requete->exists()) {
            throw ValidationException::withMessages([
                'cote' => 'Une notice existe déjà avec cette cote, ou avec ce titre, cette filière et cette année.',
            ]);
        }
    }

    private function verifierPdf(
        UploadedFile $fichier,
        ValidateurPdfMemoire $validateurPdf,
        ?Memoire $memoire = null,
    ): string {
        $cheminTemporaire = $fichier->getRealPath();

        if ($cheminTemporaire === false) {
            throw new RuntimeException('Le fichier PDF temporaire est introuvable.');
        }

        $erreur = $validateurPdf->erreur($cheminTemporaire);

        if ($erreur !== null) {
            throw ValidationException::withMessages([
                'fichier_pdf' => 'Le document n’est pas un PDF valide ou analysable. Vérifiez le fichier produit par le scanner.',
            ]);
        }

        $hash = hash_file('sha256', $cheminTemporaire);

        if ($hash === false) {
            throw new RuntimeException('Impossible de calculer l’empreinte du PDF.');
        }

        $doublon = Memoire::query()
            ->where('fichier_hash', $hash)
            ->when($memoire !== null, fn ($query) => $query->where('id', '<>', $memoire->id))
            ->exists();

        if ($doublon) {
            throw ValidationException::withMessages([
                'fichier_pdf' => 'Ce PDF est déjà associé à un mémoire du catalogue.',
            ]);
        }

        return $hash;
    }

    private function autoriserNumerisation(Memoire $memoire): void
    {
        abort_unless(
            $memoire->admin_depose
                && $memoire->etudiant_id === null
                && $memoire->fichier_pdf === null
                && $memoire->statut === 'soumis',
            404
        );
    }
}
