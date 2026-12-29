<?php

namespace App\Enums;

enum DocumentOperation: string
{
    case Recalculate = 'recalculate';
    case Finalize = 'finalize';
}
