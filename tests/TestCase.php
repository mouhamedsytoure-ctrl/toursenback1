<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    // image PNG 1x1 valide, utilisee comme scan de piece d'identite dans les tests
    public const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    private static int $sequence = 0;

    // identite complete et valide d'un locataire (champs desormais obligatoires), unique
    // a chaque appel pour ne pas declencher le controle des doublons par accident ;
    // $surcharges remplace ce que le test veut controler
    protected function identite(array $surcharges = []): array
    {
        $n = ++self::$sequence;
        return array_merge([
            'preneur_nom'              => 'Locataire',
            'preneur_prenom'           => 'Prenom' . $n,
            'preneur_telephone'        => '77 ' . str_pad((string) (1000000 + $n), 7, '0', STR_PAD_LEFT),
            'preneur_email'            => "locataire{$n}@example.com",
            'preneur_date_naissance'   => '1990-01-01',
            'preneur_piece_type'       => 'passeport',
            'preneur_piece_numero'     => 'P' . str_pad((string) $n, 8, '0', STR_PAD_LEFT),
            'preneur_piece_expiration' => now()->addYears(3)->toDateString(),
            'piece_recto'              => self::PNG,
            'mode_signature'           => 'electronique',
        ], $surcharges);
    }

    // parcours complet de signature du preneur : demande du code, saisie du code (fixe a
    // 123456 pour le test, le vrai part par email), consentement coche, signature
    protected function signerCommePreneur($signataire, string $base, int $id, string $signature, array $surcharges = [])
    {
        $this->actingAs($signataire)->postJson("{$base}/{$id}/code-signature")->assertOk();
        \App\Models\CodeSignature::latest('id')->first()->update(['code_hash' => \Illuminate\Support\Facades\Hash::make('123456')]);

        return $this->actingAs($signataire)->postJson("{$base}/{$id}/signer", array_merge([
            'role' => 'preneur', 'signature' => $signature, 'code' => '123456', 'consentement' => true,
        ], $surcharges));
    }
}
