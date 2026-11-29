<?php

namespace Tests\Feature;

use App\Models\AnneeAcademique;
use App\Models\Filiere;
use App\Models\Memoire;
use App\Models\User;
use Database\Seeders\AnneeAcademiqueSeeder;
use Database\Seeders\FiliereSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ArchiveMemoireTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->seed(FiliereSeeder::class);
        $this->seed(AnneeAcademiqueSeeder::class);
    }

    public function test_bibliothecaire_can_create_a_notice_waiting_for_scanning(): void
    {
        $biblio = User::factory()->bibliothecaire()->create();
        $donnees = $this->donneesArchive();

        $this->actingAs($biblio)
            ->get(route('archives.create'))
            ->assertOk()
            ->assertSee('Ajouter un ancien mémoire')
            ->assertSee('logiciel du scanner')
            ->assertSee('L’embargo est une période', false);

        $this->actingAs($biblio)
            ->post(route('archives.store'), $donnees)
            ->assertRedirect(route('archives.index'))
            ->assertSessionHas('success');

        $memoire = Memoire::where('titre', $donnees['titre'])->firstOrFail();

        $this->assertNull($memoire->fichier_pdf);
        $this->assertSame('soumis', $memoire->statut);
        $this->assertTrue($memoire->admin_depose);
        $this->assertFalse($memoire->pdfDisponible());
        $this->assertDatabaseCount('versions_memoires', 0);

        $this->actingAs($biblio)
            ->get(route('catalogue.show', $memoire))
            ->assertOk()
            ->assertSee('PDF indisponible');

        $this->get(route('archives.edit', $memoire))
            ->assertOk()
            ->assertSee('PDF multipage numérisé');

        $this->actingAs($biblio)
            ->get(route('validations.index'))
            ->assertOk()
            ->assertDontSee($donnees['titre'])
            ->assertDontSee('Ajouter un ancien mémoire')
            ->assertViewHas('aVerifier', 0)
            ->assertViewHas('aNumeriser', 1);

        $this->get(route('archives.index'))
            ->assertOk()
            ->assertSee($donnees['titre'])
            ->assertSee('À numériser')
            ->assertSee('Joindre le PDF');

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Anciens mémoires')
            ->assertSee(route('archives.index'));

        $this->get(route('dashboard'))
            ->assertViewHas('nbEnAttente', 0)
            ->assertViewHas('nbANumeriser', 1);
    }

    public function test_archive_without_pdf_is_not_public_or_readable_by_students(): void
    {
        $biblio = User::factory()->bibliothecaire()->create();
        $etudiant = User::factory()->create([
            'role' => 'etudiant',
            'matricule' => '20240001',
        ]);
        $donnees = $this->donneesArchive();

        $this->actingAs($biblio)->post(route('archives.store'), $donnees);
        $memoire = Memoire::where('titre', $donnees['titre'])->firstOrFail();

        $this->actingAs($etudiant)
            ->get(route('catalogue.lire', $memoire))
            ->assertForbidden();

        $this->get(route('catalogue.index'))
            ->assertOk()
            ->assertDontSee($donnees['titre']);
    }

    public function test_bibliothecaire_can_attach_a_valid_scanned_pdf_to_an_archive(): void
    {
        $biblio = User::factory()->bibliothecaire()->create();
        $donnees = $this->donneesArchive();

        $this->actingAs($biblio)->post(route('archives.store'), $donnees);
        $memoire = Memoire::where('titre', $donnees['titre'])->firstOrFail();

        $this->actingAs($biblio)
            ->put(route('archives.document', $memoire), [
                'fichier_pdf' => UploadedFile::fake()->createWithContent('archive.pdf', $this->pdfValide()),
                'droits_verifies' => '1',
            ])
            ->assertRedirect(route('validations.index'))
            ->assertSessionHas('success');

        $memoire->refresh();
        $this->assertNotNull($memoire->fichier_pdf);
        $this->assertTrue($memoire->pdfDisponible());
        $this->assertSame('soumis', $memoire->statut);
        $this->assertDatabaseHas('versions_memoires', [
            'memoire_id' => $memoire->id,
            'numero_version' => 1,
        ]);

        $this->get(route('validations.index'))
            ->assertViewHas('aVerifier', 1)
            ->assertViewHas('aNumeriser', 0);
    }

    public function test_bibliothecaire_can_upload_an_existing_pdf_when_creating_an_archive(): void
    {
        $biblio = User::factory()->bibliothecaire()->create();
        $donnees = $this->donneesArchive();
        $donnees['fichier_pdf'] = UploadedFile::fake()->createWithContent('archive-existante.pdf', $this->pdfValide());

        $this->actingAs($biblio)
            ->post(route('archives.store'), $donnees)
            ->assertRedirect(route('archives.index'));

        $memoire = Memoire::where('titre', $donnees['titre'])->firstOrFail();

        $this->assertTrue($memoire->pdfDisponible());
        $this->assertSame('soumis', $memoire->statut);
        $this->assertDatabaseHas('versions_memoires', [
            'memoire_id' => $memoire->id,
            'numero_version' => 1,
        ]);
    }

    public function test_student_cannot_access_the_archive_creation_form(): void
    {
        $etudiant = User::factory()->create([
            'role' => 'etudiant',
            'matricule' => '20240002',
        ]);

        $this->actingAs($etudiant)
            ->get(route('archives.create'))
            ->assertForbidden();
    }

    private function donneesArchive(): array
    {
        return [
            'titre' => 'Mémoire ancien à numériser',
            'auteur_nom' => 'Auteur Archive',
            'filiere_id' => Filiere::where('code', 'INFO')->value('id'),
            'annee_id' => AnneeAcademique::where('libelle', '2023-2024')->value('id'),
            'type_diplome' => 'Licence',
            'confidentialite' => 'restreint',
            'droits_verifies' => '1',
        ];
    }

    private function pdfValide(): string
    {
        $objets = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << >> /Contents 4 0 R >>',
            "<< /Length 0 >>\nstream\n\nendstream",
            '<< /Producer (archive-test) >>',
        ];
        $pdf = "%PDF-1.4\n";
        $decalages = [];

        foreach ($objets as $index => $objet) {
            $decalages[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n{$objet}\nendobj\n";
        }

        $debutXref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objets) + 1)."\n0000000000 65535 f \n";

        foreach ($decalages as $decalage) {
            $pdf .= sprintf("%010d 00000 n \n", $decalage);
        }

        return $pdf
            ."trailer\n<< /Size ".(count($objets) + 1)." /Root 1 0 R /Info 5 0 R >>\n"
            ."startxref\n{$debutXref}\n%%EOF\n";
    }
}
