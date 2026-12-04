<?php

namespace Muscobytes\Poizon\Contracts;

use Muscobytes\Poizon\Data\CatalogRequestAttempt;

interface CatalogRequestAdmission
{
    public function admit(CatalogRequestAttempt $attempt): bool;
}
