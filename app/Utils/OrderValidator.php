<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Validation côté serveur d'une commande (client + lignes produit/quantité).
 *
 * Le prix n'est jamais lu dans le formulaire : il vient de la base (paramètre $productPrices),
 * donc personne ne peut commander à un prix choisi.
 */
final class OrderValidator
{
    public const MAX_QUANTITY = 9999;
    public const MAX_LINES = 50;

    /**
     * @param array<string, mixed> $input          Données reçues du formulaire
     * @param array<int, int>      $productPrices  Produits non supprimés : identifiant => prix unitaire
     * @param array<int, string>   $customerNames  Clients non supprimés : identifiant => nom
     *
     * @return array{
     *     customer_id: int|null,
     *     lines: list<array{product_id: int, quantity: int, unit_price: int}>,
     *     rows: list<array{product_id: int|null, quantity: string}>,
     *     errors: array<string, string>
     * } `lines` : lignes valides (un produit par ligne, quantités additionnées) ;
     *   `rows` : toutes les lignes reçues, pour réafficher le formulaire ;
     *   `errors` : « customer_id », « lines » (général), et par ligne (N = numéro de la ligne, à partir de 1)
     *   « line_N_product » ou « line_N_quantity » : chaque message s'affiche sous le champ concerné
     */
    public static function validate(array $input, array $productPrices, array $customerNames): array
    {
        $errors = [];

        $customerId = null;
        $customerRaw = $input['customer_id'] ?? null;
        if (is_string($customerRaw) && preg_match('/^[0-9]{1,18}$/', $customerRaw) === 1 && isset($customerNames[(int) $customerRaw])) {
            $customerId = (int) $customerRaw;
        } else {
            $errors['customer_id'] = 'Choisissez un client.';
        }

        $rawLines = $input['lines'] ?? [];
        if (!is_array($rawLines)) {
            $rawLines = [];
        }

        $rows = [];
        /** @var array<int, int> $quantities produit => quantité totale */
        $quantities = [];
        $number = 0;
        foreach ($rawLines as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $number++;
            if ($number > self::MAX_LINES) {
                $errors['lines'] = 'Une commande ne peut pas dépasser ' . self::MAX_LINES . ' lignes.';
                break;
            }

            $productValue = $raw['product_id'] ?? '';
            $malformed = !is_string($productValue); // un tableau à la place d'un identifiant : formulaire falsifié
            $productRaw = is_string($productValue) ? trim($productValue) : '';
            $quantityRaw = isset($raw['quantity']) && is_string($raw['quantity']) ? trim($raw['quantity']) : '';
            $productId = preg_match('/^[0-9]{1,18}$/', $productRaw) === 1 ? (int) $productRaw : null;
            $rows[] = ['product_id' => $productId, 'quantity' => $quantityRaw];

            // Ligne sans produit : ligne vide, ignorée.
            if ($productRaw === '' && !$malformed) {
                continue;
            }
            if ($malformed || $productId === null || !isset($productPrices[$productId])) {
                $errors['line_' . $number . '_product'] = 'Produit introuvable.';
                continue;
            }
            if (preg_match('/^[0-9]{1,6}$/', $quantityRaw) !== 1 || (int) $quantityRaw < 1 || (int) $quantityRaw > self::MAX_QUANTITY) {
                $errors['line_' . $number . '_quantity'] = 'Quantité : un nombre entier de 1 à ' . self::MAX_QUANTITY . '.';
                continue;
            }

            $quantities[$productId] = ($quantities[$productId] ?? 0) + (int) $quantityRaw;
            if ($quantities[$productId] > self::MAX_QUANTITY) {
                $errors['line_' . $number . '_quantity'] = 'Quantité totale de ce produit trop grande (' . self::MAX_QUANTITY . ' au plus).';
            }
        }

        $hasLineError = false;
        foreach (array_keys($errors) as $key) {
            if (strpos((string) $key, 'line_') === 0 || $key === 'lines') {
                $hasLineError = true;
            }
        }
        if ($quantities === [] && !$hasLineError) {
            $errors['lines'] = 'Ajoutez au moins une ligne à la commande.';
        }

        $lines = [];
        foreach ($quantities as $productId => $quantity) {
            $lines[] = ['product_id' => $productId, 'quantity' => $quantity, 'unit_price' => $productPrices[$productId]];
        }

        return ['customer_id' => $customerId, 'lines' => $lines, 'rows' => $rows, 'errors' => $errors];
    }
}
