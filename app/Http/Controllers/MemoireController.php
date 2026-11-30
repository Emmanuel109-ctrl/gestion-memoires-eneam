<?php

namespace App\Http\Controllers;

use App\Models\AnneeAcademique;
use App\Models\Filiere;
use App\Models\HistoriqueLecture;
use App\Models\Memoire;
use App\Models\User;
use App\Models\VersionMemoire;
use App\Notifications\NouveauDepotNotification;
use App\Services\CouvertureService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class MemoireController extends Controller
{
    public function gestion(Request $request): View
    {
        $filtres = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'statut' => ['nullable', Rule::in(['soumis', 'en_verification', 'a_corriger', 'valide', 'rejete', 'a_numeriser'])],
        ]);

        $requete = Memoire::query()->with(['filiere', 'annee', 'etudiant']);

        if (($recherche = trim((string) ($filtres['q'] ?? ''))) !== '') {
            $requete->where(function ($query) use ($recherche): void {
                $motif = '%'.$recherche.'%';
                $query->where('titre', 'like', $motif)
                    ->orWhere('auteur_nom', 'like', $motif)
                    ->orWhereHas('etudiant', fn ($etudiant) => $etudiant->where('name', 'like', $motif));
            });
        }

        if (! empty($filtres['statut'])) {
            if ($filtres['statut'] === 'a_numeriser') {
                $requete->where('admin_depose', true)->whereNull('fichier_pdf');
            } else {
                $requete->where('statut', $filtres['statut']);
            }
        }

        return view('memoires.index', [
            'memoires' => $requete->orderByDesc('date_depot')->paginate(15)->withQueryString(),
            'filtres' => $filtres,
        ]);
    }

    public function miennes(Request $request): View
    {
        $memoires = Memoire::query()
            ->with(['filiere', 'annee', 'validations', 'versions'])
            ->where('etudiant_id', $request->user()->id)
            ->orderByDesc('date_depot')
            ->paginate(10);

        return view('memoires.miennes', compact('memoires'));
    }

    public function creer(Request $request): View
    {
        return view('memoires.create', [
            'filieres' => collect([$this->filiereAnnuaire($request->user())])->filter(),
            'annees' => AnneeAcademique::where('active', true)->orderByDesc('date_debut')->get(),
        ]);
    }

    public function stocker(Request $request, CouvertureService $couvertures): RedirectResponse
    {
        $donnees = $request->validate([
            'titre' => ['required', 'string', 'max:255'],
            'auteur_nom' => ['required', 'string', 'max:255'],
            'resume' => ['nullable', 'string', 'max:10000'],
            'mots_cles' => ['nullable', 'string', 'max:1000'],
            'type_diplome' => ['required', Rule::in(['Licence', 'DECOGEF'])],
            'filiere_id' => ['required', 'integer', 'exists:filieres,id'],
            'annee_id' => ['required', 'integer', Rule::exists('annees_academiques', 'id')->where('active', true)],
            'fichier' => ['required', 'file', 'mimes:pdf', 'max:40960'],
        ]);

        $fichier = $donnees['fichier'];
        $hash = hash_file('sha256', $fichier->getRealPath());

        if (Memoire::where('fichier_hash', $hash)->exists()) {
            throw ValidationException::withMessages([
                'fichier' => 'Ce fichier PDF a déjà été déposé.',
            ]);
        }

        $etudiant = $request->user();
        $filiereAnnuaire = $this->filiereAnnuaire($etudiant);

        if ($filiereAnnuaire === null || (int) $donnees['filiere_id'] !== $filiereAnnuaire->id) {
            throw ValidationException::withMessages([
                'filiere_id' => 'La filière du dépôt doit correspondre à celle de votre dossier étudiant. Contactez la bibliothèque si elle est incorrecte.',
            ]);
        }

        $chemin = $fichier->storeAs('memoires/'.$etudiant->id, Str::uuid().'.pdf', 'local');

        if ($chemin === false) {
            throw new \RuntimeException('Le fichier PDF n’a pas pu être enregistré.');
        }

        $memoire = DB::transaction(function () use ($donnees, $etudiant, $chemin, $hash): Memoire {
            $memoire = Memoire::create([
                'titre' => $donnees['titre'],
                'resume' => $donnees['resume'] ?? null,
                'mots_cles' => $donnees['mots_cles'] ?? null,
                'fichier_pdf' => $chemin,
                'fichier_hash' => $hash,
                'statut' => 'soumis',
                'confidentialite' => 'interne',
                'etudiant_id' => $etudiant->id,
                'auteur_nom' => $donnees['auteur_nom'],
                'type_diplome' => $donnees['type_diplome'],
                'filiere_id' => $donnees['filiere_id'],
                'annee_id' => $donnees['annee_id'],
                'date_depot' => now(),
            ]);

            VersionMemoire::create([
                'memoire_id' => $memoire->id,
                'fichier_pdf' => $chemin,
                'numero_version' => 1,
            ]);

            return $memoire;
        });

        $this->genererCouverture($memoire, $couvertures);
        $this->notifierPersonnel($memoire);

        return redirect()
            ->route('memoires.miennes')
            ->with('success', 'Votre mémoire a été déposé et ajouté à la file de vérification.');
    }

    public function resoumettre(Request $request, Memoire $memoire, CouvertureService $couvertures): RedirectResponse
    {
        abort_unless((int) $memoire->etudiant_id === (int) $request->user()->id, 404);
        abort_unless($memoire->statut === 'a_corriger', 403, 'Ce mémoire ne nécessite pas de correction.');

        $donnees = $request->validate([
            'memoire_id' => ['required', 'integer', Rule::in([$memoire->id])],
            'titre' => ['required', 'string', 'max:255'],
            'resume' => ['nullable', 'string', 'max:10000'],
            'mots_cles' => ['nullable', 'string', 'max:1000'],
            'fichier' => ['required', 'file', 'mimes:pdf', 'max:40960'],
        ]);

        $fichier = $donnees['fichier'];
        $hash = hash_file('sha256', $fichier->getRealPath());

        if (Memoire::where('fichier_hash', $hash)->whereKeyNot($memoire->id)->exists()) {
            throw ValidationException::withMessages([
                'fichier' => 'Ce fichier PDF a déjà été déposé pour un autre mémoire.',
            ]);
        }

        $chemin = $fichier->storeAs(
            'memoires/'.$request->user()->id,
            Str::uuid().'.pdf',
            'local'
        );

        if ($chemin === false) {
            throw new \RuntimeException('Le fichier PDF corrigé n’a pas pu être enregistré.');
        }

        $memoire = DB::transaction(function () use ($memoire, $donnees, $chemin, $hash): Memoire {
            $numeroVersion = (int) $memoire->versions()->max('numero_version') + 1;

            VersionMemoire::create([
                'memoire_id' => $memoire->id,
                'fichier_pdf' => $chemin,
                'numero_version' => $numeroVersion,
            ]);

            $memoire->update([
                'titre' => $donnees['titre'],
                'resume' => $donnees['resume'] ?? null,
                'mots_cles' => $donnees['mots_cles'] ?? null,
                'fichier_pdf' => $chemin,
                'fichier_hash' => $hash,
                'statut' => 'soumis',
                'date_depot' => now(),
            ]);

            return $memoire;
        });

        $this->genererCouverture($memoire, $couvertures);
        $this->notifierPersonnel($memoire);

        return redirect()
            ->route('memoires.miennes')
            ->with('success', 'Votre version corrigée a été envoyée à la bibliothèque.');
    }

    public function index(Request $request): View
    {
        $filtres = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'filiere' => ['nullable', 'integer', 'exists:filieres,id'],
            'annee' => ['nullable', 'integer', 'exists:annees_academiques,id'],
            'type_diplome' => ['nullable', 'string', 'max:50'],
            'tri' => ['nullable', Rule::in(['recents', 'anciens', 'titre', 'auteur', 'consultes'])],
        ]);

        $requete = Memoire::query()
            ->with(['filiere', 'annee'])
            ->visiblesPour($request->user())
            ->where('statut', 'valide');

        if (($recherche = trim((string) ($filtres['q'] ?? ''))) !== '') {
            $requete->where(function (Builder $q) use ($recherche): void {
                $motif = '%'.$recherche.'%';

                if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                    $q->whereFullText(['titre', 'resume', 'mots_cles'], $recherche);
                } else {
                    $q->where('titre', 'like', $motif)
                        ->orWhere('resume', 'like', $motif)
                        ->orWhere('mots_cles', 'like', $motif);
                }

                $q->orWhere('auteur_nom', 'like', $motif);
            });
        }

        if (! empty($filtres['filiere'])) {
            $requete->where('filiere_id', $filtres['filiere']);
        }

        if (! empty($filtres['annee'])) {
            $requete->where('annee_id', $filtres['annee']);
        }

        if (! empty($filtres['type_diplome'])) {
            $requete->where('type_diplome', $filtres['type_diplome']);
        }

        $tri = $filtres['tri'] ?? 'recents';

        $requete = match ($tri) {
            'anciens' => $requete->orderBy('date_depot'),
            'titre' => $requete->orderBy('titre'),
            'auteur' => $requete->orderBy('auteur_nom'),
            'consultes' => $requete->orderByDesc('vues')->orderByDesc('date_depot'),
            default => $requete->orderByDesc('date_depot'),
        };

        $typesDiplome = Memoire::query()
            ->visiblesPour($request->user())
            ->where('statut', 'valide')
            ->whereNotNull('type_diplome')
            ->distinct()
            ->orderBy('type_diplome')
            ->pluck('type_diplome');

        $memoires = $requete
            ->paginate(12)
            ->withQueryString();

        return view('catalogue.index', [
            'memoires' => $memoires,
            'filieres' => Filiere::orderBy('nom')->get(),
            'annees' => AnneeAcademique::orderByDesc('date_debut')->get(),
            'typesDiplome' => $typesDiplome,
            'filtres' => $filtres,
            'recherche' => $recherche ?? '',
            'tri' => $tri,
        ]);
    }

    public function show(Memoire $memoire): View
    {
        $this->authorize('view', $memoire);

        $memoire->load(['filiere', 'annee']);

        $utilisateur = request()->user();

        return view('catalogue.show', [
            'memoire' => $memoire,
            'peutLire' => $utilisateur !== null && $utilisateur->can('read', $memoire),
            'peutTelecharger' => $utilisateur !== null && $utilisateur->can('download', $memoire),
            'pdfDisponible' => $memoire->pdfDisponible(),
            'estFavori' => $utilisateur !== null
                && $utilisateur->favoris()->whereKey($memoire->id)->exists(),
        ]);
    }

    /**
     * Page de garde publique : uniquement l'image, jamais le PDF complet.
     */
    public function couverture(Memoire $memoire, CouvertureService $couvertures): Response
    {
        $this->authorize('view', $memoire);

        return $couvertures->reponse($memoire);
    }

    /**
     * Lecteur PDF intégré : la visionneuse occupe l'écran, le PDF reste
     * servi par la route privée `catalogue.lire`.
     */
    public function lecteur(Memoire $memoire): View
    {
        $this->authorize('read', $memoire);
        abort_unless($memoire->pdfDisponible(), 404, "Le fichier de ce mémoire n'est pas encore disponible.");

        $memoire->load(['filiere', 'annee']);

        return view('catalogue.lecteur', [
            'memoire' => $memoire,
            'peutTelecharger' => request()->user()?->can('download', $memoire) ?? false,
        ]);
    }

    public function lire(Memoire $memoire): BinaryFileResponse
    {
        $this->authorize('read', $memoire);

        $chemin = $this->chemin($memoire);

        $this->journaliserLecture($memoire);

        return response()
            ->file($chemin, ['Content-Type' => 'application/pdf'])
            ->setContentDisposition('inline', $this->nomFichier($memoire));
    }

    public function telecharger(Memoire $memoire): BinaryFileResponse
    {
        $this->authorize('download', $memoire);

        $chemin = $this->chemin($memoire);

        $this->journaliser($memoire, 'telechargement');

        return response()->download($chemin, $this->nomFichier($memoire), [
            'Content-Type' => 'application/pdf',
        ]);
    }

    /**
     * Rend la page de garde dès le dépôt, pour que le catalogue n'affiche
     * jamais un aperçu vide. Un échec de rendu ne bloque jamais le dépôt :
     * le service de couverture renvoie alors son visuel de repli.
     */
    private function genererCouverture(Memoire $memoire, CouvertureService $couvertures): void
    {
        if ($memoire->fichier_pdf === null) {
            return;
        }

        $pdf = Storage::disk('local')->path($memoire->fichier_pdf);

        if (! is_file($pdf)) {
            return;
        }

        try {
            $couvertures->generer($memoire, $pdf);
        } catch (\Throwable) {
            //
        }
    }

    /**
     * Prévient les agents actifs qu'un nouveau dépôt attend une vérification.
     */
    private function notifierPersonnel(Memoire $memoire): void
    {
        User::query()
            ->where('actif', true)
            ->whereIn('role', ['admin', 'bibliothecaire'])
            ->get()
            ->each(fn (User $utilisateur) => $utilisateur->notify(new NouveauDepotNotification($memoire)));
    }

    private function chemin(Memoire $memoire): string
    {
        abort_unless(
            $memoire->pdfDisponible(),
            404,
            "Le fichier de ce mémoire n'est pas encore disponible."
        );

        return Storage::disk('local')->path($memoire->fichier_pdf);
    }

    private function filiereAnnuaire(User $etudiant): ?Filiere
    {
        $filiere = trim((string) $etudiant->etudiantEneam?->filiere);

        if ($filiere === '') {
            return null;
        }

        $valeur = mb_strtolower($filiere);

        return Filiere::query()
            ->whereRaw('LOWER(code) = ?', [$valeur])
            ->orWhereRaw('LOWER(nom) = ?', [$valeur])
            ->first();
    }

    private function nomFichier(Memoire $memoire): string
    {
        return (Str::slug($memoire->titre) ?: 'memoire').'.pdf';
    }

    private function journaliser(Memoire $memoire, string $type): void
    {
        if (auth()->check()) {
            HistoriqueLecture::create([
                'user_id' => auth()->id(),
                'memoire_id' => $memoire->id,
                'type' => $type,
            ]);
        }
    }

    private function journaliserLecture(Memoire $memoire): void
    {
        $utilisateurId = auth()->id();

        if ($utilisateurId === null) {
            return;
        }

        DB::transaction(function () use ($memoire, $utilisateurId): void {
            $memoireVerrouille = Memoire::query()
                ->whereKey($memoire->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lectureRecente = HistoriqueLecture::query()
                ->where('user_id', $utilisateurId)
                ->where('memoire_id', $memoire->id)
                ->where('type', 'lecture')
                ->where('created_at', '>=', now()->subDay())
                ->exists();

            if ($lectureRecente) {
                return;
            }

            HistoriqueLecture::create([
                'user_id' => $utilisateurId,
                'memoire_id' => $memoire->id,
                'type' => 'lecture',
            ]);
            $memoireVerrouille->increment('vues');
        });
    }
}
