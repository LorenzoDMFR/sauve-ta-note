<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function boot(): void
    {
        // Every date is computed and stored in UTC; Twig converts to Europe/Paris for display.
        date_default_timezone_set('UTC');
        parent::boot();
    }
}
