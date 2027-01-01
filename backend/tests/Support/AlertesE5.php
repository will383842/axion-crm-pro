<?php

namespace Tests\Support;

use App\Models\User;
use App\Socle\Alertes\AlerteMail;
use App\Socle\Alertes\NotificationCreee;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** Alertes allumées avec un destinataire qui a un compte dans l'espace : cloche et courriel observables, rien ne part. */
final class AlertesE5
{
    public const ADRESSE = 'alertes-e5@example.test';

    public static function allumer(string $ws): void
    {
        Mail::fake();
        Event::fake([NotificationCreee::class]);
        Cache::flush();
        User::create([
            'id' => (string) Str::uuid(),
            'email' => self::ADRESSE,
            'name' => 'Personne des alertes',
            'password_hash' => Hash::make('SomePass!1234'),
            'current_workspace_id' => $ws,
            'first_login_completed_at' => now(),
        ]);
        config(['alertes.actif' => true, 'alertes.email.destinataire' => self::ADRESSE, 'alertes.email.seconde_adresse' => '']);
    }

    /** @return list<string> titres écrits dans la cloche du destinataire */
    public static function cloche(): array
    {
        return array_map(strval(...), DB::table('notifications')->join('users', 'users.id', '=', 'notifications.user_id')
            ->where('users.email', self::ADRESSE)->orderBy('notifications.created_at')->pluck('notifications.title')->all());
    }

    public static function courriels(): int
    {
        return Mail::sent(AlerteMail::class)->count();
    }
}
