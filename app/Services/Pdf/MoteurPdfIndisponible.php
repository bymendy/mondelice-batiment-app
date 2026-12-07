<?php

namespace App\Services\Pdf;

use RuntimeException;

/**
 * Le moteur de PDF ne répond pas, ou n'a pas renvoyé un PDF (lot P2).
 */
class MoteurPdfIndisponible extends RuntimeException
{
}
