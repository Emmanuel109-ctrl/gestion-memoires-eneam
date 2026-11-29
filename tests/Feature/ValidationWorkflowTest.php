<?php

namespace Tests\Feature;

use App\Models\AnneeAcademique;
use App\Models\Filiere;
use App\Models\Memoire;
use App\Models\User;
use App\Models\Validation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ValidationWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_bibliothecaire_can_open_the_queue_and_examination_form(): void
    {
        $bibliothecaire = User::factory()->bibliothecaire()->create();
        $memoire = $this->createMemoire();

        $this->actingAs($bibliothecaire)
            ->get(route('validations.index'))
            ->assertOk()
            ->assertSee('File de validation')
            ->assertSee('Examiner');

        $this->get(route('validations.show', $memoire))
            ->assertOk()
            ->assertSee('Contrôle de conformité')
            ->assertSee(route('catalogue.lecteur', $memoire))
            ->assertSee('Commentaire / motif');
    }

    public function test_new_decision_form_does_not_reuse_the_previous_decision(): void
    {
        $bibliothecaire = User::factory()->bibliothecaire()->create();
        $memoire = $this->createMemoire();
        Validation::create([
            'memoire_id' => $memoire->id,
            'statut' => 'a_corriger',
            'motif' => 'Ancien motif à ne pas reprendre.',
            'conforme_version_papier' => true,
            'format_conforme' => true,
            'date_decision' => now(),
        ]);

        $contenu = $this->actingAs($bibliothecaire)
            ->get(route('validations.show', $memoire))
            ->assertOk()
            ->assertSee('Ancien motif à ne pas reprendre.')
            ->getContent();

        $this->assertStringNotContainsString('name="statut" value="a_corriger" checked', $contenu);
        $this->assertStringNotContainsString('name="conforme_version_papier" value="1" checked', $contenu);
        $this->assertStringNotContainsString('name="format_conforme" value="1" checked', $contenu);
        $this->assertStringNotContainsString('maxlength="5000">Ancien motif à ne pas reprendre.', $contenu);
    }

    public function test_validation_requires_both_compliance_checks_and_an_available_pdf(): void
    {
        $bibliothecaire = User::factory()->bibliothecaire()->create();
        $memoire = $this->createMemoire();
        $pdf = $memoire->fichier_pdf;
        Storage::disk('local')->delete($pdf);

        $this->actingAs($bibliothecaire)
            ->get(route('validations.show', $memoire))
            ->assertOk()
            ->assertSee('Le fichier PDF n’est pas disponible.')
            ->assertDontSee('Examiner le PDF dans le lecteur')
            ->assertSee('disabled', false);

        $this->actingAs($bibliothecaire)
            ->patch(route('validations.update', $memoire), ['statut' => 'valide'])
            ->assertSessionHasErrors('fichier_pdf');

        Storage::disk('local')->put($pdf, '%PDF-1.4 test');

        $this->actingAs($bibliothecaire)
            ->patch(route('validations.update', $memoire), ['statut' => 'valide'])
            ->assertSessionHasErrors(['conforme_version_papier', 'format_conforme']);

        $this->actingAs($bibliothecaire)
            ->patch(route('validations.update', $memoire), [
                'statut' => 'valide',
                'conforme_version_papier' => '1',
                'format_conforme' => '1',
            ])
            ->assertRedirect(route('validations.index'));
    }

    public function test_bibliothecaire_can_record_a_decision_with_required_reason(): void
    {
        $bibliothecaire = User::factory()->bibliothecaire()->create();
        $memoire = $this->createMemoire();

        $this->actingAs($bibliothecaire)
            ->patch(route('validations.update', $memoire), [
                'statut' => 'rejete',
                'conforme_version_papier' => '1',
            ])
            ->assertSessionHasErrors('motif');

        $this->assertDatabaseHas('memoires', [
            'id' => $memoire->id,
            'statut' => 'en_verification',
        ]);
        $this->assertDatabaseMissing('validations', ['memoire_id' => $memoire->id]);

        $this->actingAs($bibliothecaire)
            ->patch(route('validations.update', $memoire), [
                'statut' => 'rejete',
                'motif' => 'Le PDF ne correspond pas à la version papier.',
                'conforme_version_papier' => '1',
            ])
            ->assertRedirect(route('validations.index'));

        $validation = Validation::where('memoire_id', $memoire->id)->firstOrFail();

        $this->assertSame('rejete', $validation->statut);
        $this->assertSame($bibliothecaire->id, $validation->validateur_id);
        $this->assertSame('Le PDF ne correspond pas à la version papier.', $validation->motif);
        $this->assertTrue($validation->conforme_version_papier);
        $this->assertFalse($validation->format_conforme);
        $this->assertNotNull($validation->date_decision);
        $this->assertDatabaseHas('memoires', [
            'id' => $memoire->id,
            'statut' => 'rejete',
        ]);
    }

    public function test_each_decision_is_preserved_and_admin_can_review_the_history(): void
    {
        $bibliothecaire = User::factory()->bibliothecaire()->create(['name' => 'Biblio ENEAM']);
        $admin = User::factory()->admin()->create();
        $memoire = $this->createMemoire();

        $this->actingAs($bibliothecaire)
            ->patch(route('validations.update', $memoire), [
                'statut' => 'a_corriger',
                'motif' => 'Ajouter la page de garde.',
            ])
            ->assertRedirect(route('validations.index'));

        $memoire->update(['statut' => 'soumis']);

        $this->actingAs($bibliothecaire)
            ->patch(route('validations.update', $memoire), [
                'statut' => 'valide',
                'conforme_version_papier' => '1',
                'format_conforme' => '1',
            ])
            ->assertRedirect(route('validations.index'));

        $this->assertSame(2, Validation::where('memoire_id', $memoire->id)->count());

        $this->actingAs($admin)
            ->get(route('validations.historique'))
            ->assertOk()
            ->assertSee('Historique des décisions')
            ->assertSee('Mémoire de test')
            ->assertSee('Biblio ENEAM')
            ->assertSee('Ajouter la page de garde.');

        $this->actingAs($bibliothecaire)
            ->get(route('validations.historique'))
            ->assertForbidden();
    }

    public function test_admin_can_export_the_filtered_decision_history_as_safe_csv(): void
    {
        $admin = User::factory()->admin()->create();
        $memoire = $this->createMemoire();
        Validation::create([
            'memoire_id' => $memoire->id,
            'statut' => 'a_corriger',
            'motif' => '=1+1',
            'date_decision' => now(),
        ]);

        $response = $this->actingAs($admin)
            ->get(route('validations.historique.export', ['statut' => 'a_corriger']));

        $response->assertDownload('historique-decisions-'.now()->format('Ymd').'.csv');
        $this->assertStringContainsString("'=1+1", $response->streamedContent());
    }

    public function test_students_cannot_access_the_validation_queue(): void
    {
        $student = User::factory()->create();

        $this->actingAs($student)
            ->get(route('validations.index'))
            ->assertForbidden();
    }

    private function createMemoire(): Memoire
    {
        $filiere = Filiere::create([
            'nom' => 'Informatique de gestion',
            'code' => 'INFO',
            'description' => 'Filière de Licence (Bac+3)',
        ]);
        $annee = AnneeAcademique::create([
            'libelle' => '2026-2027',
            'date_debut' => '2026-10-01',
            'date_fin' => '2027-07-31',
            'active' => true,
        ]);

        Storage::fake('local');
        Storage::disk('local')->put('memoires/test.pdf', '%PDF-1.4 test');

        return Memoire::create([
            'titre' => 'Mémoire de test',
            'fichier_pdf' => 'memoires/test.pdf',
            'filiere_id' => $filiere->id,
            'annee_id' => $annee->id,
            'statut' => 'en_verification',
        ]);
    }
}
