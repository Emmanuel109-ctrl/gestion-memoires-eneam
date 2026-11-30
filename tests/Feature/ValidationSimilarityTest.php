<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreeDonneesMemoires;
use Tests\TestCase;

class ValidationSimilarityTest extends TestCase
{
    use CreeDonneesMemoires;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::disk('local')->put('memoires/test.pdf', '%PDF-1.4 contenu de test');
    }

    public function test_validator_sees_similar_already_validated_work_without_automatic_rejection(): void
    {
        $validateur = User::factory()->bibliothecaire()->create();
        $dejaValide = $this->creerMemoire([
            'titre' => 'Analyse du système informatique pour la gestion des archives scolaires',
            'resume' => 'Analyse des outils numériques et des méthodes de gestion des archives dans les établissements scolaires.',
        ]);
        $aExaminer = $this->creerMemoire([
            'titre' => 'Analyse d’un système informatique consacré à la gestion des archives scolaires',
            'resume' => 'Analyse des outils numériques et des méthodes de gestion des archives dans les établissements scolaires.',
            'statut' => 'en_verification',
        ]);

        $this->actingAs($validateur)
            ->get(route('validations.show', $aExaminer))
            ->assertOk()
            ->assertSee('Vérification des similitudes')
            ->assertSee($dejaValide->titre)
            ->assertSee('titre : 92 %')
            ->assertSee('Une similitude n’est pas, à elle seule, une preuve de plagiat.');

        $this->assertDatabaseHas('memoires', [
            'id' => $aExaminer->id,
            'statut' => 'en_verification',
        ]);
    }

    public function test_one_shared_word_does_not_create_a_similarity_alert(): void
    {
        $validateur = User::factory()->bibliothecaire()->create();
        $this->creerMemoire([
            'titre' => 'Gestion universitaire des registres archivistiques',
            'resume' => 'Catalogage bibliographique des anciens dossiers administratifs conservés localement.',
        ]);
        $aExaminer = $this->creerMemoire([
            'titre' => 'Gestion agricole des récoltes saisonnières',
            'resume' => 'Prévision climatique des cultures vivrières selon les données pluviométriques régionales.',
            'statut' => 'en_verification',
        ]);

        $this->actingAs($validateur)
            ->get(route('validations.show', $aExaminer))
            ->assertOk()
            ->assertSee('Aucun mémoire validé suffisamment proche');
    }
}
