<?php

namespace Tests\Feature;

use App\Models\AnneeAcademique;
use App\Models\Filiere;
use App\Models\Memoire;
use App\Models\User;
use App\Models\Validation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_a_staff_account(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('users.store'), [
                'name' => 'Alice Bibliothécaire',
                'email' => 'Alice.Biblio@ENEAM.BJ',
                'role' => 'bibliothecaire',
                'password' => 'motdepasse123',
                'password_confirmation' => 'motdepasse123',
            ])
            ->assertRedirect(route('users.index'));

        $compte = User::where('email', 'alice.biblio@eneam.bj')->firstOrFail();

        $this->assertSame('bibliothecaire', $compte->role);
        $this->assertTrue($compte->actif);
        $this->assertTrue(Hash::check('motdepasse123', $compte->password));
    }

    public function test_admin_cannot_create_a_student_account_from_this_page(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('users.store'), [
                'name' => 'Étudiant indu',
                'email' => 'etudiant.indesirable@eneam.bj',
                'role' => 'etudiant',
                'password' => 'motdepasse123',
                'password_confirmation' => 'motdepasse123',
            ])
            ->assertSessionHasErrors('role');

        $this->assertDatabaseMissing('users', ['email' => 'etudiant.indesirable@eneam.bj']);
    }

    public function test_admin_cannot_deactivate_their_own_account(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->patch(route('users.toggle', $admin))
            ->assertSessionHas('error');

        $this->assertTrue($admin->fresh()->actif);
    }

    public function test_admin_can_deactivate_another_staff_account(): void
    {
        $admin = User::factory()->admin()->create();
        $bibliothecaire = User::factory()->bibliothecaire()->create();

        $this->actingAs($admin)
            ->patch(route('users.toggle', $bibliothecaire))
            ->assertSessionHas('success');

        $this->assertFalse($bibliothecaire->fresh()->actif);

        $this->actingAs($admin)
            ->patch(route('users.toggle', $bibliothecaire))
            ->assertSessionHas('success');

        $this->assertTrue($bibliothecaire->fresh()->actif);
    }

    public function test_only_an_admin_can_manage_staff_accounts(): void
    {
        $bibliothecaire = User::factory()->bibliothecaire()->create();
        $etudiant = User::factory()->create();

        $this->actingAs($bibliothecaire)->get(route('users.index'))->assertForbidden();
        $this->actingAs($etudiant)->get(route('users.create'))->assertForbidden();
    }

    public function test_staff_page_lists_registered_accounts(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Admin Test']);
        $bibliothecaire = User::factory()->bibliothecaire()->create(['name' => 'Biblio Test']);

        $this->actingAs($admin)
            ->get(route('users.index'))
            ->assertOk()
            ->assertSee('Comptes et accès')
            ->assertSee('Admin Test')
            ->assertSee('Biblio Test');
    }

    public function test_admin_can_delete_a_staff_account_without_history(): void
    {
        $admin = User::factory()->admin()->create();
        $bibliothecaire = User::factory()->bibliothecaire()->create();

        $this->actingAs($admin)
            ->delete(route('users.destroy', $bibliothecaire))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('users', ['id' => $bibliothecaire->id]);
    }

    public function test_admin_can_delete_a_student_account_without_deposit(): void
    {
        $admin = User::factory()->admin()->create();
        $etudiant = User::factory()->create();

        $this->actingAs($admin)
            ->delete(route('users.destroy', $etudiant))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('users', ['id' => $etudiant->id]);
    }

    public function test_admin_cannot_delete_their_own_account(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->delete(route('users.destroy', $admin))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('users', ['id' => $admin->id]);
    }

    public function test_admin_cannot_delete_an_account_that_deposited_a_memoire(): void
    {
        $admin = User::factory()->admin()->create();
        $etudiant = User::factory()->create();
        $this->createMemoire($etudiant);

        $this->actingAs($admin)
            ->delete(route('users.destroy', $etudiant))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('users', ['id' => $etudiant->id]);
    }

    public function test_admin_cannot_delete_an_account_with_validation_history(): void
    {
        $admin = User::factory()->admin()->create();
        $bibliothecaire = User::factory()->bibliothecaire()->create();
        $memoire = $this->createMemoire();

        Validation::create([
            'memoire_id' => $memoire->id,
            'validateur_id' => $bibliothecaire->id,
            'statut' => 'valide',
        ]);

        $this->actingAs($admin)
            ->delete(route('users.destroy', $bibliothecaire))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('users', ['id' => $bibliothecaire->id]);
    }

    public function test_only_an_admin_can_delete_accounts(): void
    {
        $bibliothecaire = User::factory()->bibliothecaire()->create();
        $etudiant = User::factory()->create();

        $this->actingAs($bibliothecaire)
            ->delete(route('users.destroy', $etudiant))
            ->assertForbidden();

        $this->actingAs($etudiant)
            ->delete(route('users.destroy', $bibliothecaire))
            ->assertForbidden();

        $this->assertDatabaseHas('users', ['id' => $etudiant->id]);
        $this->assertDatabaseHas('users', ['id' => $bibliothecaire->id]);
    }

    private function createMemoire(?User $etudiant = null): Memoire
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

        return Memoire::create([
            'titre' => 'Mémoire de test',
            'fichier_pdf' => 'memoires/test.pdf',
            'filiere_id' => $filiere->id,
            'annee_id' => $annee->id,
            'etudiant_id' => $etudiant?->id,
            'statut' => 'en_verification',
        ]);
    }
}
