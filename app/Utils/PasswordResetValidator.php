<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Validation côté serveur des formulaires « mot de passe oublié ».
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
}
