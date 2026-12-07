<?php

declare(strict_types=1);

namespace App\Controller;

use flight\Engine;

/**
 * Page d'accueil (/) : renvoie vers le catalogue des produits, visible par tout le monde.
 */
class HomeController
{
    /** @var Engine<object> */
    private $app;

    /**
     * @param Engine<object> $app
     */
    public function __construct(Engine $app)
    {
        $this->app = $app;
    }

    public function index(): void
    {
        $this->app->redirect('/products');
    }
}
