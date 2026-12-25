<?php

use App\Providers\AppServiceProvider;
use App\Providers\AuthServiceProvider;
use App\Providers\CanalPartnersServiceProvider;
use App\Providers\CanauxSignesServiceProvider;
use App\Providers\EnvoiServiceProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\MockServicesProvider;
use App\Providers\PannesServiceProvider;
use App\Providers\ProvenanceTiersServiceProvider;
use App\Providers\RouteServiceProvider;
use App\Providers\TelescopeServiceProvider;
use App\Socle\Demarrage\GardeRoleApplicatif;
use App\Socle\Demarrage\GardesDemarrage;

return [
    CanauxSignesServiceProvider::class,
    CanalPartnersServiceProvider::class,
    ProvenanceTiersServiceProvider::class,
    PannesServiceProvider::class,
    AppServiceProvider::class,
    AuthServiceProvider::class,
    HorizonServiceProvider::class,
    MockServicesProvider::class,
    TelescopeServiceProvider::class,
    RouteServiceProvider::class,
    GardesDemarrage::class,
    GardeRoleApplicatif::class,
    EnvoiServiceProvider::class,
];
