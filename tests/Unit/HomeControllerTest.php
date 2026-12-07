<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\HomeController;
use flight\Engine;
use PHPUnit\Framework\TestCase;

class HomeControllerTest extends TestCase
{
    public function testIndexRedirectsToTheProductCatalogue(): void
    {
        // redirect() est une méthode « magique » d'Engine, pas une vraie méthode
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['redirect'])
            ->getMock();

        $app->expects($this->once())->method('redirect')->with('/products');

        $controller = new HomeController($app);
        $controller->index();
    }
}
