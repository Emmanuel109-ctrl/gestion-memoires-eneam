<?php

namespace Tests\Feature;

use App\Models\HistoriqueLecture;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreeDonneesMemoires;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use CreeDonneesMemoires;
    use RefreshDatabase;

    public function test_guests_see_the_public_home_and_are_redirected_from_dashboard(): void
    {
        $this->get('/')->assertOk();
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_admin_sees_the_admin_dashboard(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('Tableau de bord — Administration')
            ->assertSee('Répartition par statut');

        $this->get(route('memoires.index'))
            ->assertOk()
            ->assertSee('Gestion des mémoires');
    }

    public function test_admin_consultation_metrics_exclude_downloads(): void
    {
        $admin = User::factory()->admin()->create();
        $memoireAvecTelechargements = $this->creerMemoire(['titre' => 'Lecture et téléchargements']);
        $memoireLePlusLu = $this->creerMemoire(['titre' => 'Plus lu']);

        HistoriqueLecture::create([
            'user_id' => $admin->id,
            'memoire_id' => $memoireAvecTelechargements->id,
            'type' => 'lecture',
        ]);
        foreach (range(1, 3) as $index) {
            HistoriqueLecture::create([
                'user_id' => $admin->id,
                'memoire_id' => $memoireAvecTelechargements->id,
                'type' => 'telechargement',
            ]);
        }
        foreach (range(1, 2) as $index) {
            HistoriqueLecture::create([
                'user_id' => $admin->id,
                'memoire_id' => $memoireLePlusLu->id,
                'type' => 'lecture',
            ]);
        }

        $this->actingAs($admin)
            ->get('/dashboard')
            ->assertOk()
            ->assertViewHas('nbConsultations', 3)
            ->assertViewHas('nbTelechargements', 3)
            ->assertViewHas('topConsultes', fn ($top) => $top->first()->memoire_id === $memoireLePlusLu->id
                && (int) $top->first()->total === 2);
    }

    public function test_bibliothecaire_sees_the_library_dashboard(): void
    {
        $biblio = User::factory()->bibliothecaire()->create();

        $this->actingAs($biblio)
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('Tableau de bord — Bibliothèque')
            ->assertSee('File de vérification');

        $this->get(route('memoires.index'))->assertOk();
    }

    public function test_etudiant_sees_his_own_dashboard(): void
    {
        $etudiant = User::factory()->create([
            'role' => 'etudiant',
            'matricule' => '20240001',
        ]);

        $this->actingAs($etudiant)
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('Mon espace étudiant')
            ->assertSee('20240001');

        $this->get(route('memoires.miennes'))
            ->assertOk()
            ->assertSee('Mes mémoires');
        $this->get(route('memoires.create'))
            ->assertOk()
            ->assertSee('Déposer un mémoire');
    }

    public function test_authenticated_user_sees_the_public_home_page(): void
    {
        $user = User::factory()->create(['matricule' => '20240003']);

        $this->actingAs($user)
            ->get('/')
            ->assertOk()
            ->assertSee('Mon espace');
    }
}
