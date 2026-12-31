<?php

namespace App\Contracts;

/**
 * Marker contract for company-wide shared master entities (without store_id)
 * whose deletion and active-status toggling are restricted to Company-Level users.
 */
interface CompanyWideSharedEntity {}
