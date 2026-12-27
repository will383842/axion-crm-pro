<?php

namespace Tests\Support;

use App\Crm\Emails\VerificationEmail;
use Illuminate\Support\Facades\DB;

/** Une boîte générale vérifiée, à l'état de joignabilité enregistré donné. Données fictives. */
final class FicheJoignable
{
    /** @return array<string, string> */
    public static function attributs(string $email, string $etat): array
    {
        return ['email_generic' => $email, 'joignabilite' => $etat, 'signals' => (string) json_encode(['email_generic_verification' => [
            'statut' => VerificationEmail::VALIDE, 'verifie_par' => VerificationEmail::SOURCE,
            'empreinte' => VerificationEmail::empreinte($email), 'type' => 'generique',
        ]])];
    }

    public static function etat(int $id): ?string
    {
        $etat = DB::table('companies')->where('id', $id)->value('joignabilite');

        return $etat === null ? null : (string) $etat;
    }
}
