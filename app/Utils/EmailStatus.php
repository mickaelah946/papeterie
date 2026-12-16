<?php

declare(strict_types=1);

namespace App\Utils;

use flight\database\SimplePdo;
use flight\util\Collection;

/**
 * L'adresse e-mail de la personne connectée est-elle vérifiée ?
 *
 * La réponse est relue dans la base à chaque question (jamais gardée dans la session) : dès qu'un lien est confirmé,
 * les commandes se débloquent, et si le compte a disparu, la réponse est « non vérifiée » (donc bloqué).
 *
 * Sert au bandeau « Vérifiez votre adresse » (menu des pages) et à VerifiedEmailMiddleware (création et modification des commandes).
 */
class EmailStatus
{
    /** @var Auth */
    private $auth;

    /** @var SimplePdo */
    private $db;

    public function __construct(Auth $auth, SimplePdo $db)
    {
        $this->auth = $auth;
        $this->db = $db;
    }

    /**
     * Vrai seulement si quelqu'un est connecté ET que son compte existe ET que son adresse est vérifiée.
     */
    public function isVerified(): bool
    {
        $user = $this->auth->user();
        if ($user === null) {
            return false;
        }

        $rows = $this->db->fetchAll('SELECT email_verified_at FROM users WHERE id = ?', [$user['id']]);
        if (!isset($rows[0])) {
            return false;
        }
        $row = $rows[0] instanceof Collection ? $rows[0]->getData() : $rows[0];

        return $row['email_verified_at'] !== null;
    }

    /**
     * Vrai quand une personne est connectée mais que son adresse n'est pas vérifiée : c'est ce qui affiche le bandeau.
     * (Un visiteur n'a pas d'adresse à vérifier : faux.)
     */
    public function isPending(): bool
    {
        return $this->auth->check() && !$this->isVerified();
    }
}
