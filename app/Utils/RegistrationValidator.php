<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Validation côté serveur du formulaire d'inscription.
 * Le rôle n'est volontairement pas lu ici : un nouveau compte est toujours « utilisateur ».
 */
final class RegistrationValidator
{
    public const NAME_MAX = 100;
    public const EMAIL_MAX = 150;
    public const PASSWORD_MIN = 8;
    /** bcrypt ignore tout ce qui dépasse 72 octets : on refuse plutôt que de tronquer en silence. */
    public const PASSWORD_MAX_BYTES = 72;

    /**
     * @param array<string, mixed> $input Données reçues du formulaire
     *
     * @return array{
     *     data: array{name: string, email: string, password: string},
     *     errors: array<string, string>
     * } `data.email` est en minuscules ; `data.password` n'est jamais à réafficher
     */
    public static function validate(array $input): array
    {
        $name = self::text($input, 'name');
        $email = mb_strtolower(self::text($input, 'email'));
        // Le mot de passe n'est pas « trimmé » : les espaces en font partie.
        $password = isset($input['password']) && is_string($input['password']) ? $input['password'] : '';
        $confirmation = isset($input['password_confirmation']) && is_string($input['password_confirmation'])
            ? $input['password_confirmation']
            : '';

        $errors = [];

        if ($name === '') {
            $errors['name'] = 'Le nom est obligatoire.';
        } elseif (mb_strlen($name) > self::NAME_MAX) {
            $errors['name'] = 'Le nom ne doit pas dépasser ' . self::NAME_MAX . ' caractères.';
        }

        if ($email === '') {
            $errors['email'] = 'L\'adresse e-mail est obligatoire.';
        } elseif (mb_strlen($email) > self::EMAIL_MAX) {
            $errors['email'] = 'L\'e-mail ne doit pas dépasser ' . self::EMAIL_MAX . ' caractères.';
        } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'L\'adresse e-mail n\'est pas valide.';
        }

        if ($password === '') {
            $errors['password'] = 'Le mot de passe est obligatoire.';
        } elseif (mb_strlen($password) < self::PASSWORD_MIN) {
            $errors['password'] = 'Le mot de passe doit contenir au moins ' . self::PASSWORD_MIN . ' caractères.';
        } elseif (strlen($password) > self::PASSWORD_MAX_BYTES) {
            $errors['password'] = 'Le mot de passe est trop long (' . self::PASSWORD_MAX_BYTES . ' octets au plus).';
        } elseif ($password === $email) {
            $errors['password'] = 'Le mot de passe ne doit pas être identique à l\'adresse e-mail.';
        }

        if (!isset($errors['password']) && !hash_equals($password, $confirmation)) {
            $errors['password_confirmation'] = 'Les deux mots de passe ne sont pas identiques.';
        }

        return [
            'data' => ['name' => $name, 'email' => $email, 'password' => $password],
            'errors' => $errors,
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function text(array $input, string $key): string
    {
        $value = $input[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }
}
