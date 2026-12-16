<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Validation côté serveur des formulaires « mot de passe oublié » : la demande du lien et le choix du nouveau mot de passe.
 */
final class PasswordResetValidator
{
    /**
     * Formulaire de demande de lien : seule l'adresse e-mail est lue.
     *
     * Ces erreurs disent seulement si l'adresse est bien écrite, jamais si un compte existe : le message qui suit
     * l'envoi est le même dans les deux cas.
     *
     * @param array<string, mixed> $input Données reçues du formulaire
     *
     * @return array{email: string, errors: array<string, string>} `email` est en minuscules
     */
    public static function validateRequest(array $input): array
    {
        $value = $input['email'] ?? null;
        $email = mb_strtolower(is_string($value) ? trim($value) : '');

        $errors = [];
        if ($email === '') {
            $errors['email'] = 'L\'adresse e-mail est obligatoire.';
        } elseif (mb_strlen($email) > RegistrationValidator::EMAIL_MAX) {
            $errors['email'] = 'L\'e-mail ne doit pas dépasser ' . RegistrationValidator::EMAIL_MAX . ' caractères.';
        } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'L\'adresse e-mail n\'est pas valide.';
        }

        return ['email' => $email, 'errors' => $errors];
    }

    /**
     * Formulaire du nouveau mot de passe (page ouverte avec le lien reçu par e-mail).
     * Mêmes règles que l'inscription : 8 caractères au moins, 72 octets au plus (limite de bcrypt), différent de l'adresse e-mail,
     * et la confirmation identique. Le mot de passe n'est pas « trimmé » : les espaces en font partie.
     *
     * @param array<string, mixed> $input Données reçues du formulaire
     * @param string               $email L'adresse du compte (pour refuser un mot de passe identique à l'adresse)
     *
     * @return array{password: string, errors: array<string, string>} `password` n'est jamais à réafficher
     */
    public static function validateNewPassword(array $input, string $email): array
    {
        $password = isset($input['password']) && is_string($input['password']) ? $input['password'] : '';
        $confirmation = isset($input['password_confirmation']) && is_string($input['password_confirmation'])
            ? $input['password_confirmation']
            : '';

        $errors = [];
        if ($password === '') {
            $errors['password'] = 'Le mot de passe est obligatoire.';
        } elseif (mb_strlen($password) < RegistrationValidator::PASSWORD_MIN) {
            $errors['password'] = 'Le mot de passe doit contenir au moins ' . RegistrationValidator::PASSWORD_MIN . ' caractères.';
        } elseif (strlen($password) > RegistrationValidator::PASSWORD_MAX_BYTES) {
            $errors['password'] = 'Le mot de passe est trop long (' . RegistrationValidator::PASSWORD_MAX_BYTES . ' octets au plus).';
        } elseif (mb_strtolower($password) === mb_strtolower($email)) {
            $errors['password'] = 'Le mot de passe ne doit pas être identique à l\'adresse e-mail.';
        }

        if (!isset($errors['password']) && !hash_equals($password, $confirmation)) {
            $errors['password_confirmation'] = 'Les deux mots de passe ne sont pas identiques.';
        }

        return ['password' => $password, 'errors' => $errors];
    }
}
