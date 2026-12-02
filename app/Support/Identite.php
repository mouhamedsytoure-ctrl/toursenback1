<?php

namespace App\Support;

// Normalise les donnees d'identite avant comparaison : sans ca, "77 123 45 67" et
// "+221771234567" (ou "1 234 567" et "1234567") passent pour deux personnes differentes
// et le controle des doublons est contourne par une simple faute de frappe.
class Identite
{
    // renvoie "+221XXXXXXXXX" pour un numero senegalais, "+<chiffres>" pour un numero
    // etranger, ou null si ce n'est pas un numero exploitable
    public static function telephone(?string $telephone): ?string
    {
        $chiffres = preg_replace('/\D+/', '', (string) $telephone);
        if (str_starts_with($chiffres, '00')) {
            $chiffres = substr($chiffres, 2);
        }
        if (strlen($chiffres) === 9) {
            return '+221' . $chiffres;
        }
        if (strlen($chiffres) === 12 && str_starts_with($chiffres, '221')) {
            return '+' . $chiffres;
        }
        if (strlen($chiffres) >= 8 && strlen($chiffres) <= 15 && ! str_starts_with($chiffres, '221')) {
            return '+' . $chiffres;
        }
        return null;
    }

    // majuscules, sans espaces/tirets/points : "1 234-567 a" -> "1234567A"
    public static function piece(?string $numero): ?string
    {
        $n = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) $numero));
        return $n !== '' ? $n : null;
    }

    public static function email(?string $email): ?string
    {
        $e = mb_strtolower(trim((string) $email));
        return $e !== '' ? $e : null;
    }

    // "awa.diallo@gmail.com" -> "aw***@gmail.com", pour afficher ou un code a ete envoye
    // sans exposer l'adresse complete
    public static function masquerEmail(?string $email): string
    {
        $email = (string) $email;
        if (! str_contains($email, '@')) {
            return '***';
        }
        [$local, $domaine] = explode('@', $email, 2);
        return mb_substr($local, 0, 2) . '***@' . $domaine;
    }
}
