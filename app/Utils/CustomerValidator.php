<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Validation côté serveur du formulaire client.
 * La validation du navigateur (required, type="email") n'est qu'une aide : celle-ci fait foi.
 */
final class CustomerValidator
{
    public const NAME_MAX = 100;
    public const PHONE_MAX = 20;
    public const PHONE_MIN_DIGITS = 6;
    public const EMAIL_MAX = 150;
    public const ADDRESS_MAX = 255;

    /**
     * @param array<string, mixed> $input Données reçues du formulaire
     *
     * @return array{
     *     data: array{name: string, phone: string|null, email: string|null, address: string|null},
     *     errors: array<string, string>
     * } `data` contient les valeurs nettoyées (champ facultatif vide = null), `errors` un message par champ invalide
     */
    public static function validate(array $input): array
    {
        $name = self::text($input, 'name');
        $phone = self::text($input, 'phone');
        $email = self::text($input, 'email');
        $address = self::text($input, 'address');

        $errors = [];

        if ($name === '') {
            $errors['name'] = 'Le nom est obligatoire.';
        } elseif (mb_strlen($name) > self::NAME_MAX) {
            $errors['name'] = 'Le nom ne doit pas dépasser ' . self::NAME_MAX . ' caractères.';
        }

        if ($phone !== '') {
            $digits = (int) preg_match_all('/[0-9]/', $phone);
            if (
                preg_match('/^[0-9 +().\-]+$/', $phone) !== 1
                || $digits < self::PHONE_MIN_DIGITS
                || mb_strlen($phone) > self::PHONE_MAX
            ) {
                $errors['phone'] = 'Téléphone invalide : chiffres, espaces, +, -, . et parenthèses '
                    . '(au moins ' . self::PHONE_MIN_DIGITS . ' chiffres, ' . self::PHONE_MAX . ' caractères au plus).';
            }
        }

        if ($email !== '') {
            if (mb_strlen($email) > self::EMAIL_MAX) {
                $errors['email'] = 'L\'e-mail ne doit pas dépasser ' . self::EMAIL_MAX . ' caractères.';
            } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $errors['email'] = 'L\'adresse e-mail n\'est pas valide.';
            }
        }

        if (mb_strlen($address) > self::ADDRESS_MAX) {
            $errors['address'] = 'L\'adresse ne doit pas dépasser ' . self::ADDRESS_MAX . ' caractères.';
        }

        return [
            'data' => [
                'name' => $name,
                'phone' => $phone !== '' ? $phone : null,
                'email' => $email !== '' ? $email : null,
                'address' => $address !== '' ? $address : null,
            ],
            'errors' => $errors,
        ];
    }

    /**
     * Texte nettoyé (espaces retirés). Tout ce qui n'est pas une chaîne (tableau, etc.) devient une chaîne vide.
     *
     * @param array<string, mixed> $input
     */
    private static function text(array $input, string $key): string
    {
        $value = $input[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }
}
