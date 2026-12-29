<?php

namespace App\Contracts;

interface FinalizableDocument
{
    public function isDraft(): bool;

    public function isFinalized(): bool;
}
