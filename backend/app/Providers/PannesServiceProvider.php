<?php

namespace App\Providers;

use App\Support\Pannes\HorizonPannesSobres;
use App\Support\Pannes\RapportPanne;
use App\Support\Pannes\TachesEchoueesSobres;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Horizon\Contracts\JobRepository;

/** Branche le rapport de panne sobre sur la file, Horizon et le planificateur. Le rapport global, lui, est dans `bootstrap/app.php`. */
class PannesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(JobRepository::class, HorizonPannesSobres::class);
        $this->app->extend('queue.failer', fn (FailedJobProviderInterface $registre): FailedJobProviderInterface => $registre instanceof DatabaseUuidFailedJobProvider
            ? new TachesEchoueesSobres($this->app->make('db'), (string) config('queue.failed.database'), (string) config('queue.failed.table'))
            : $registre);
    }

    public function boot(): void
    {
        Event::listen(static fn (JobProcessing $e) => RapportPanne::tacheCommencee($e->connectionName, $e->job));
        Event::listen(static fn (JobProcessed $e) => RapportPanne::tacheFinie($e->job));
        Event::listen(static fn (JobExceptionOccurred $e) => RapportPanne::tacheFinie($e->job, $e->exception));
        Event::listen(static fn (ScheduledTaskFailed $e) => RapportPanne::planifieeEchouee($e));
    }
}
