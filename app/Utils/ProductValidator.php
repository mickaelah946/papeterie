<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Validation côté serveur du formulaire produit.
 * La validation du navigateur n'est qu'une aide : celle-ci fait foi.
 * SQLite accepte du texte (« abc ») dans une colonne INTEGER : c'est donc ici qu'on vérifie les entiers.
 */
final class ProductValidator
{
    public const NAME_MAX = 100;
    public const PRICE_MIN = 1;
    public const PRICE_MAX = 10000000;
    public const STOCK_MIN = 0;
    public const STOCK_MAX = 1000000;

    /**
     * @param array<string, mixed> $input       Données reçues du formulaire
     * @param list<int>            $categoryIds Identifiants des catégories qui existent
     *
     * @return array{
     *     values: array{name: string, category_id: string, price: string, stock: string},
     *     data: array{category_id: int, name: string, price: int, stock: int}|null,
     *     errors: array<string, string>
     * } `values` : ce qui a été saisi (pour réafficher le formulaire) ;
     *   `data` : les valeurs prêtes pour la base, ou null s'il y a au moins une erreur ;
     *   `errors` : un message par champ invalide
     */
    public static function validate(array $input, array $categoryIds): array
    {
        $values = [
            'name' => self::text($input, 'name'),
            'category_id' => self::text($input, 'category_id'),
            'price' => self::text($input, 'price'),
            'stock' => self::text($input, 'stock'),
        ];

        $errors = [];

        if ($values['name'] === '') {
            $errors['name'] = 'Le nom est obligatoire.';
        } elseif (mb_strlen($values['name']) > self::NAME_MAX) {
            $errors['name'] = 'Le nom ne doit pas dépasser ' . self::NAME_MAX . ' caractères.';
        }

        $categoryId = self::integer($values['category_id']);
        if ($values['category_id'] === '') {
            $errors['category_id'] = 'Choisissez une catégorie.';
        } elseif ($categoryId === null || !in_array($categoryId, $categoryIds, true)) {
            $errors['category_id'] = 'Cette catégorie n\'existe pas.';
        }

        $price = self::integer($values['price']);
        if ($values['price'] === '') {
            $errors['price'] = 'Le prix est obligatoire.';
        } elseif ($price === null) {
            $errors['price'] = 'Le prix doit être un nombre entier (chiffres seulement, sans espace, virgule ni signe).';
        } elseif ($price < self::PRICE_MIN || $price > self::PRICE_MAX) {
            $errors['price'] = 'Le prix doit être compris entre ' . self::PRICE_MIN . ' et ' . self::PRICE_MAX . ' Ar.';
        }

        $stock = self::integer($values['stock']);
        if ($values['stock'] === '') {
            $errors['stock'] = 'Le stock est obligatoire (0 si le produit est en rupture).';
        } elseif ($stock === null) {
            $errors['stock'] = 'Le stock doit être un nombre entier (chiffres seulement, sans espace, virgule ni signe).';
        } elseif ($stock < self::STOCK_MIN || $stock > self::STOCK_MAX) {
            $errors['stock'] = 'Le stock doit être compris entre ' . self::STOCK_MIN . ' et ' . self::STOCK_MAX . '.';
        }

        $data = null;
        if ($errors === []) {
            $data = [
                'category_id' => (int) $categoryId,
                'name' => $values['name'],
                'price' => (int) $price,
                'stock' => (int) $stock,
            ];
        }

        return ['values' => $values, 'data' => $data, 'errors' => $errors];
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

    /**
     * Entier positif ou nul écrit avec des chiffres seulement (1 à 9 chiffres), sinon null.
     * Refuse « abc », « 12,5 », « -3 », « 1e3 », « 0x10 » et les nombres trop grands.
     */
    private static function integer(string $value): ?int
    {
        if (preg_match('/^[0-9]{1,9}$/D', $value) !== 1) {
            return null;
        }

        return (int) $value;
    }
}
