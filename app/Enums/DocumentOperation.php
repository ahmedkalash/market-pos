<?php

namespace App\Enums;

/**
 * Operations tracked in document lifecycle telemetry and failure handling.
 */
enum DocumentOperation: string
{
    case Recalculate = 'recalculate';
    case Finalize = 'finalize';
}
