<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
        $response->assertSee("C'est votre première connexion ?", false)
            ->assertSee('Vous choisirez votre mot de passe pendant cette étape.', false)
            ->assertSee('Activer mon compte étudiant')
            ->assertSee('images/etudiants-uniforme.jpg')
            ->assertSee('autocomplete="off"', false);
    }

    public function test_login_form_does_not_restore_a_previously_entered_identifier(): void
    {
        $this->withSession([
            '_old_input' => ['identifiant' => 'previous@example.test'],
        ])->get('/login')
            ->assertOk()
            ->assertDontSee('value="previous@example.test"', false);
    }

    public function test_users_can_authenticate_using_the_login_screen(): void
    {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'identifiant' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $this->post('/login', [
            'identifiant' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_inactive_users_can_not_authenticate(): void
    {
        $user = User::factory()->inactif()->create([
            'matricule' => '20249999',
        ]);

        $this->post('/login', [
            'identifiant' => '20249999',
            'password' => 'password',
        ])->assertSessionHasErrors('identifiant');

        $this->assertGuest();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect('/');
    }
}
