<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Validation côté serveur des deux formulaires du profil : nom et e-mail, puis mot de passe.
 * Aucun champ « rôle » n'est lu ici : on ne prend dans la requête que les champs listés.
 */
final class ProfileValidator
{
    /**
     * @param array<string, mixed> $input Données reçues du formulaire
     *
     * @return array{
     *     data: array{name: string, email: string},
     *     errors: array<string, string>
     * } `data.email` est en minuscules
     */
    public static function validateInfo(array $input): array
    {
        $name = self::text($input, 'name');
        $email = mb_strtolower(self::text($input, 'email'));

        $errors = [];

        if ($name === '') {
            $errors['name'] = 'Le nom est obligatoire.';
        } elseif (mb_strlen($name) > RegistrationValidator::NAME_MAX) {
            $errors['name'] = 'Le nom ne doit pas dépasser ' . RegistrationValidator::NAME_MAX . ' caractères.';
        }

        if ($email === '') {
            $errors['email'] = 'L\'adresse e-mail est obligatoire.';
        } elseif (mb_strlen($email) > RegistrationValidator::EMAIL_MAX) {
            $errors['email'] = 'L\'e-mail ne doit pas dépasser ' . RegistrationValidator::EMAIL_MAX . ' caractères.';
        } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'L\'adresse e-mail n\'est pas valide.';
        }

        return ['data' => ['name' => $name, 'email' => $email], 'errors' => $errors];
    }

    /**
     * Règles du nouveau mot de passe (les mêmes que pour l'inscription).
     * Le mot de passe actuel est seulement vérifié ici comme « rempli » ; la comparaison avec la base se fait dans le contrôleur.
     *
     * @param array<string, mixed> $input Données reçues du formulaire
     * @param string               $email E-mail du compte (le mot de passe ne doit pas lui être identique)
     *
     * @return array{
     *     current: string,
     *     new: string,
     *     errors: array<string, string>
     * } Les mots de passe ne sont jamais à réafficher dans la page
     */
    public static function validatePassword(array $input, string $email): array
    {
        $current = self::raw($input, 'current_password');
        $new = self::raw($input, 'new_password');
        $confirmation = self::raw($input, 'new_password_confirmation');

        $errors = [];

        if ($current === '') {
            $errors['current_password'] = 'Saisissez votre mot de passe actuel.';
        }

        if ($new === '') {
            $errors['new_password'] = 'Le nouveau mot de passe est obligatoire.';
        } elseif (mb_strlen($new) < RegistrationValidator::PASSWORD_MIN) {
            $errors['new_password'] = 'Le mot de passe doit contenir au moins ' . RegistrationValidator::PASSWORD_MIN . ' caractères.';
        } elseif (strlen($new) > RegistrationValidator::PASSWORD_MAX_BYTES) {
            $errors['new_password'] = 'Le mot de passe est trop long (' . RegistrationValidator::PASSWORD_MAX_BYTES . ' octets au plus).';
        } elseif (mb_strtolower($new) === mb_strtolower($email)) {
            $errors['new_password'] = 'Le mot de passe ne doit pas être identique à l\'adresse e-mail.';
        } elseif ($current !== '' && hash_equals($current, $new)) {
            $errors['new_password'] = 'Le nouveau mot de passe doit être différent de l\'ancien.';
        }

        if (!isset($errors['new_password']) && !hash_equals($new, $confirmation)) {
            $errors['new_password_confirmation'] = 'Les deux mots de passe ne sont pas identiques.';
        }

        return ['current' => $current, 'new' => $new, 'errors' => $errors];
    }

    /**
     * Texte nettoyé (espaces retirés). Tout ce qui n'est pas une chaîne (tableau, etc.) devient une chaîne vide.
     *
     * @param array<string, mixed> $input
     */
    private static function text(array $input, string $key): string
    {
        return trim(self::raw($input, $key));
    }

    /**
     * Texte tel quel (pour les mots de passe : les espaces en font partie).
     *
     * @param array<string, mixed> $input
     */
    private static function raw(array $input, string $key): string
    {
        $value = $input[$key] ?? null;

        return is_string($value) ? $value : '';
    }
}
