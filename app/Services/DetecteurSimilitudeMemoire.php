<?php

namespace App\Services;

use App\Models\Memoire;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class DetecteurSimilitudeMemoire
{
    private const SEUIL_SIMILITUDE = 0.3;

    private const MOTS_VIDES = [
        'avec', 'chez', 'dans', 'des', 'donc', 'elle', 'elles', 'entre', 'est',
        'etre', 'leur', 'leurs', 'mais', 'meme', 'notre', 'nous', 'par', 'pas',
        'pour', 'qui', 'que', 'sans', 'ses', 'son', 'sont', 'sous', 'sur',
        'une', 'vers', 'votre', 'vous', 'afin', 'ainsi', 'comme', 'cette',
        'ces', 'depuis', 'dont', 'plus', 'tout', 'tous',
    ];

    /**
     * Compare le titre et le résumé avec les mémoires déjà validés.
     *
     * @return Collection<int, array{memoire: Memoire, titre: int, resume: int, score: int}>
     */
    public function trouver(Memoire $memoire): Collection
    {
        return Memoire::query()
            ->select(['id', 'titre', 'resume', 'auteur_nom', 'filiere_id', 'annee_id'])
            ->with(['filiere', 'annee'])
            ->where('statut', 'valide')
            ->whereKeyNot($memoire->getKey())
            ->get()
            ->map(function (Memoire $candidat) use ($memoire): array {
                $similariteTitre = $this->similarite($memoire->titre, $candidat->titre);
                $similariteResume = $this->similarite($memoire->resume ?? '', $candidat->resume ?? '');

                return [
                    'memoire' => $candidat,
                    'titre' => (int) round($similariteTitre * 100),
                    'resume' => (int) round($similariteResume * 100),
                    'score' => (int) round(max($similariteTitre, $similariteResume) * 100),
                ];
            })
            ->filter(fn (array $candidat): bool => $candidat['score'] >= self::SEUIL_SIMILITUDE * 100)
            ->sortByDesc('score')
            ->take(5)
            ->values();
    }

    private function similarite(string $premier, string $second): float
    {
        $premiersMots = $this->motsSignificatifs($premier);
        $secondsMots = $this->motsSignificatifs($second);

        if ($premiersMots === [] || $secondsMots === []) {
            return 0.0;
        }

        if ($premiersMots === $secondsMots) {
            return 1.0;
        }

        $communs = count(array_intersect($premiersMots, $secondsMots));

        if ($communs < 2) {
            return 0.0;
        }

        return (2 * $communs) / (count($premiersMots) + count($secondsMots));
    }

    /**
     * @return list<string>
     */
    private function motsSignificatifs(string $texte): array
    {
        $texte = Str::ascii(mb_strtolower($texte));
        $texte = preg_replace('/[^a-z0-9]+/', ' ', $texte) ?? '';
        $mots = preg_split('/\s+/', trim($texte), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter(
            $mots,
            fn (string $mot): bool => strlen($mot) >= 3 && ! in_array($mot, self::MOTS_VIDES, true)
        )));
    }
}
