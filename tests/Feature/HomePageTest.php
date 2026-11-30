<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreeDonneesMemoires;
use Tests\TestCase;

class HomePageTest extends TestCase
{
    use CreeDonneesMemoires;
    use RefreshDatabase;

    public function test_author_count_splits_semicolon_and_legacy_et_separators(): void
    {
        $this->creerMemoire([
            'auteur_nom' => 'Awa HOUNKPE ; Kossi ADJOVI',
        ]);
        $this->creerMemoire([
            'titre' => 'Mémoire avec ancien séparateur',
            'auteur_nom' => 'Mariam SOGLO et Paul DOSSOU',
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('images/etudiants-uniforme.jpg')
            ->assertSee('2+')
            ->assertViewHas('nbAuteurs', 4);
    }
}
