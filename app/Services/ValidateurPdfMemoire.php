<?php

namespace App\Services;

use Smalot\PdfParser\Parser;
use Throwable;

class ValidateurPdfMemoire
{
    public function erreur(string $chemin): ?string
    {
        try {
            $document = (new Parser)->parseFile($chemin);

            if ($document->getPages() === []) {
                return 'aucune page PDF valide.';
            }
        } catch (Throwable $exception) {
            return $exception->getMessage();
        }

        return null;
    }
}
