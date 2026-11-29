<?php

namespace Tests\Feature;

use App\Models\Memoire;
use Database\Seeders\AnneeAcademiqueSeeder;
use Database\Seeders\FiliereSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MemoireImportTest extends TestCase
{
    use RefreshDatabase;

    private ?string $dossier = null;

    protected function tearDown(): void
    {
        if ($this->dossier !== null && is_dir($this->dossier)) {
            foreach (scandir($this->dossier) ?: [] as $fichier) {
                if ($fichier !== '.' && $fichier !== '..' && is_file($this->dossier.DIRECTORY_SEPARATOR.$fichier)) {
                    unlink($this->dossier.DIRECTORY_SEPARATOR.$fichier);
                }
            }

            rmdir($this->dossier);
        }

        parent::tearDown();
    }

    private function dossierImport(): string
    {
        Storage::fake('local');
        $this->seed(FiliereSeeder::class);
        $this->seed(AnneeAcademiqueSeeder::class);

        $this->dossier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'eneam-memoires-'.uniqid();
        mkdir($this->dossier);

        return $this->dossier;
    }

    private function ecrireManifeste(string $dossier, string $contenu): string
    {
        $manifeste = $dossier.DIRECTORY_SEPARATOR.'memoires.csv';
        file_put_contents($manifeste, $contenu);

        return $manifeste;
    }

    private function contenuPdfValide(string $marqueur = 'test'): string
    {
        $objets = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << >> /Contents 4 0 R >>',
            "<< /Length 0 >>\nstream\n\nendstream",
            '<< /Producer ('.$marqueur.') >>',
        ];
        $pdf = "%PDF-1.4\n";
        $decalages = [];

        foreach ($objets as $index => $objet) {
            $decalages[] = strlen($pdf);
            $numero = $index + 1;
            $pdf .= "{$numero} 0 obj\n{$objet}\nendobj\n";
        }

        $debutXref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objets) + 1)."\n";
        $pdf .= "0000000000 65535 f \n";

        foreach ($decalages as $decalage) {
            $pdf .= sprintf("%010d 00000 n \n", $decalage);
        }

        $pdf .= "trailer\n<< /Size ".(count($objets) + 1)." /Root 1 0 R /Info 5 0 R >>\n";
        $pdf .= "startxref\n{$debutXref}\n%%EOF\n";

        return $pdf;
    }

    public function test_manifest_import_copies_the_pdf_into_private_storage(): void
    {
        $dossier = $this->dossierImport();
        $pdf = $dossier.DIRECTORY_SEPARATOR.'memoire-test.pdf';
        file_put_contents($pdf, $this->contenuPdfValide());

        $manifeste = $dossier.DIRECTORY_SEPARATOR.'memoires.csv';
        file_put_contents($manifeste, implode("\n", [
            'fichier;titre;auteur;matricule;filiere;annee;type_diplome;confidentialite;telechargement_autorise;resume;mots_cles;date_soutenance;date_embargo;couverture_page',
            '"memoire-test.pdf";"Mémoire importé";"Étudiant Test";"";"INFO";"2025-2026";"Licence";"public";"1";"Résumé.";"test";"2026-07-31";"";"0"',
        ]));

        $this->artisan('eneam:importer-memoires', [
            '--manifeste' => $manifeste,
            '--source' => $dossier,
            '--sans-couvertures' => true,
        ])->assertSuccessful();

        $memoire = Memoire::where('titre', 'Mémoire importé')->firstOrFail();

        $this->assertSame('valide', $memoire->statut);
        $this->assertTrue(Storage::disk('local')->exists($memoire->fichier_pdf));
        $this->assertSame(
            hash_file('sha256', $pdf),
            $memoire->fichier_hash
        );

    }

    public function test_row_without_a_readable_pdf_is_reported_and_skipped(): void
    {
        $dossier = $this->dossierImport();
        $manifeste = $this->ecrireManifeste($dossier, implode("\n", [
            'fichier;titre;filiere;annee',
            '"absent.pdf";"Mémoire sans fichier";"INFO";"2025-2026"',
        ]));

        $this->artisan('eneam:importer-memoires', [
            '--manifeste' => $manifeste,
            '--source' => $dossier,
            '--sans-couvertures' => true,
        ])->assertFailed();

        $this->assertDatabaseMissing('memoires', ['titre' => 'Mémoire sans fichier']);
    }

    public function test_non_pdf_content_with_a_pdf_extension_is_reported_and_skipped(): void
    {
        $dossier = $this->dossierImport();
        file_put_contents($dossier.DIRECTORY_SEPARATOR.'memoire.pdf', '<html>ceci n’est pas un PDF</html>');
        $manifeste = $this->ecrireManifeste($dossier, implode("\n", [
            'fichier;titre;filiere;annee',
            '"memoire.pdf";"Faux PDF";"INFO";"2025-2026"',
        ]));

        $this->artisan('eneam:importer-memoires', [
            '--manifeste' => $manifeste,
            '--source' => $dossier,
            '--sans-couvertures' => true,
        ])->assertFailed();

        $this->assertDatabaseMissing('memoires', ['titre' => 'Faux PDF']);
    }

    public function test_import_defaults_unspecified_access_to_restricted_and_no_download(): void
    {
        $dossier = $this->dossierImport();
        file_put_contents($dossier.DIRECTORY_SEPARATOR.'memoire.pdf', $this->contenuPdfValide());
        $manifeste = $this->ecrireManifeste($dossier, implode("\n", [
            'fichier;titre;filiere;annee',
            '"memoire.pdf";"Mémoire à accès prudent";"INFO";"2025-2026"',
        ]));

        $this->artisan('eneam:importer-memoires', [
            '--manifeste' => $manifeste,
            '--source' => $dossier,
            '--sans-couvertures' => true,
        ])->assertSuccessful();

        $this->assertDatabaseHas('memoires', [
            'titre' => 'Mémoire à accès prudent',
            'confidentialite' => 'restreint',
            'telechargement_autorise' => false,
        ]);
    }

    public function test_invalid_manifest_date_is_reported_without_importing_the_row(): void
    {
        $dossier = $this->dossierImport();
        file_put_contents($dossier.DIRECTORY_SEPARATOR.'memoire.pdf', $this->contenuPdfValide());
        $manifeste = $this->ecrireManifeste($dossier, implode("\n", [
            'fichier;titre;filiere;annee;date_soutenance',
            '"memoire.pdf";"Mémoire date invalide";"INFO";"2025-2026";"2026-02-31"',
        ]));

        $this->artisan('eneam:importer-memoires', [
            '--manifeste' => $manifeste,
            '--source' => $dossier,
            '--sans-couvertures' => true,
        ])->assertFailed();

        $this->assertDatabaseMissing('memoires', ['titre' => 'Mémoire date invalide']);
    }

    public function test_cote_identifies_an_existing_notice_even_if_its_title_changes(): void
    {
        $dossier = $this->dossierImport();
        file_put_contents($dossier.DIRECTORY_SEPARATOR.'memoire.pdf', $this->contenuPdfValide());
        $manifeste = $this->ecrireManifeste($dossier, implode("\n", [
            'fichier;titre;filiere;annee;cote',
            '"memoire.pdf";"Titre initial";"INFO";"2025-2026";"INFO-2025-001"',
        ]));

        $options = [
            '--manifeste' => $manifeste,
            '--source' => $dossier,
            '--sans-couvertures' => true,
        ];
        $this->artisan('eneam:importer-memoires', $options)->assertSuccessful();

        file_put_contents($manifeste, implode("\n", [
            'fichier;titre;filiere;annee;cote',
            '"memoire.pdf";"Titre corrigé";"INFO";"2025-2026";"INFO-2025-001"',
        ]));
        $this->artisan('eneam:importer-memoires', $options)->assertSuccessful();

        $this->assertSame(1, Memoire::count());
        $this->assertDatabaseHas('memoires', [
            'titre' => 'Titre corrigé',
            'cote' => 'INFO-2025-001',
        ]);
    }

    public function test_duplicate_manifest_notice_is_reported_instead_of_updated_twice(): void
    {
        $dossier = $this->dossierImport();
        file_put_contents($dossier.DIRECTORY_SEPARATOR.'memoire.pdf', $this->contenuPdfValide());
        $manifeste = $this->ecrireManifeste($dossier, implode("\n", [
            'fichier;titre;filiere;annee',
            '"memoire.pdf";"Notice en doublon";"INFO";"2025-2026"',
            '"memoire.pdf";"Notice en doublon";"INFO";"2025-2026"',
        ]));

        $this->artisan('eneam:importer-memoires', [
            '--manifeste' => $manifeste,
            '--source' => $dossier,
            '--sans-couvertures' => true,
        ])->assertFailed();

        $this->assertSame(1, Memoire::where('titre', 'Notice en doublon')->count());
    }

    public function test_distinct_cotes_keep_same_title_notices_separate(): void
    {
        $dossier = $this->dossierImport();
        file_put_contents($dossier.DIRECTORY_SEPARATOR.'memoire-1.pdf', $this->contenuPdfValide('premier'));
        file_put_contents($dossier.DIRECTORY_SEPARATOR.'memoire-2.pdf', $this->contenuPdfValide('second'));
        $manifeste = $this->ecrireManifeste($dossier, implode("\n", [
            'fichier;titre;filiere;annee;cote',
            '"memoire-1.pdf";"Titre partagé";"INFO";"2025-2026";"ARCH-001"',
            '"memoire-2.pdf";"Titre partagé";"INFO";"2025-2026";"ARCH-002"',
        ]));

        $this->artisan('eneam:importer-memoires', [
            '--manifeste' => $manifeste,
            '--source' => $dossier,
            '--sans-couvertures' => true,
        ])->assertSuccessful();

        $this->assertSame(2, Memoire::where('titre', 'Titre partagé')->count());
        $this->assertDatabaseHas('memoires', ['cote' => 'ARCH-001']);
        $this->assertDatabaseHas('memoires', ['cote' => 'ARCH-002']);
    }

    public function test_invalid_access_value_is_reported_and_never_defaults_to_public(): void
    {
        $dossier = $this->dossierImport();
        file_put_contents($dossier.DIRECTORY_SEPARATOR.'memoire.pdf', $this->contenuPdfValide());
        $manifeste = $this->ecrireManifeste($dossier, implode("\n", [
            'fichier;titre;filiere;annee;confidentialite;telechargement_autorise',
            '"memoire.pdf";"Notice avec accès invalide";"INFO";"2025-2026";"publique";"peut-être"',
        ]));

        $this->artisan('eneam:importer-memoires', [
            '--manifeste' => $manifeste,
            '--source' => $dossier,
            '--sans-couvertures' => true,
        ])->assertFailed();

        $this->assertDatabaseMissing('memoires', ['titre' => 'Notice avec accès invalide']);
    }
}
