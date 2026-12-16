<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\EmailVerificationController;
use App\Controller\PasswordResetController;
use App\Controller\ProfileController;
use App\Utils\CustomerValidator;
use App\Utils\OrderFilter;
use App\Utils\OrderValidator;
use App\Utils\PasswordResetValidator;
use PHPUnit\Framework\TestCase;

/**
 * Le tableau des règles (docs/regles-validation.md) doit rester exact.
 *
 * Ces tests lisent le document et le comparent au code : si un message ou une limite change dans le code
 * sans que le document soit mis à jour, un test échoue. Ils vérifient aussi que les limites posées dans le
 * navigateur (maxlength, min, max) ne dépassent jamais celles du serveur.
 */
class RulesDocumentTest extends TestCase
{
    private function read(string $relativePath): string
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);
        $this->assertIsString($content, $relativePath . ' est introuvable');

        return $content;
    }

    /**
     * Les morceaux de texte trouvés par un motif (le test échoue si le motif ne correspond à rien).
     *
     * @return array<int, string>
     */
    private function capture(string $pattern, string $subject): array
    {
        if (preg_match($pattern, $subject, $found) !== 1) {
            $this->fail('Motif introuvable : ' . $pattern);
        }

        return $found;
    }

    /**
     * @param array<int, string> $messages
     */
    private function assertAllInDocument(array $messages): void
    {
        $document = $this->read('docs/regles-validation.md');
        foreach ($messages as $message) {
            $this->assertStringContainsString($message, $document, 'Message absent de docs/regles-validation.md : ' . $message);
        }
    }

    public function testEveryCustomerMessageIsInTheDocument(): void
    {
        $messages = [];
        foreach ([
            ['name' => ''],
            ['name' => str_repeat('a', CustomerValidator::NAME_MAX + 1)],
            ['name' => 'Rakoto', 'phone' => 'abc'],
            ['name' => 'Rakoto', 'email' => str_repeat('a', CustomerValidator::EMAIL_MAX) . '@x.mg'],
            ['name' => 'Rakoto', 'email' => 'pas-un-email'],
            ['name' => 'Rakoto', 'address' => str_repeat('a', CustomerValidator::ADDRESS_MAX + 1)],
        ] as $input) {
            $messages = array_merge($messages, array_values(CustomerValidator::validate($input)['errors']));
        }

        $this->assertCount(6, array_unique($messages), 'Un message a été ajouté ou retiré : mettre à jour ce test et le document.');
        $this->assertAllInDocument($messages);
    }

    public function testEveryOrderMessageIsInTheDocument(): void
    {
        $prices = [3 => 500];
        $customers = [2 => 'Cabinet Rakoto'];
        $messages = [];
        foreach ([
            ['customer_id' => '', 'lines' => [['product_id' => '3', 'quantity' => '1']]],
            ['customer_id' => '2'],
            ['customer_id' => '2', 'lines' => array_fill(0, OrderValidator::MAX_LINES + 1, ['product_id' => '3', 'quantity' => '1'])],
            ['customer_id' => '2', 'lines' => [['product_id' => '99', 'quantity' => '1']]],
            ['customer_id' => '2', 'lines' => [['product_id' => '3', 'quantity' => '0']]],
            ['customer_id' => '2', 'lines' => [['product_id' => '3', 'quantity' => '9000'], ['product_id' => '3', 'quantity' => '1000']]],
        ] as $input) {
            $messages = array_merge($messages, array_values(OrderValidator::validate($input, $prices, $customers)['errors']));
        }

        $this->assertCount(6, array_unique($messages), 'Un message a été ajouté ou retiré : mettre à jour ce test et le document.');
        $this->assertAllInDocument($messages);
    }

    public function testEveryOrderFilterMessageIsInTheDocument(): void
    {
        $messages = [];
        foreach ([['from' => 'abc'], ['from' => '2026-12-08', 'to' => '2026-12-01']] as $query) {
            $messages[] = (string) OrderFilter::resolve($query)['error'];
        }

        $this->assertCount(2, array_unique($messages), 'Un message a été ajouté ou retiré : mettre à jour ce test et le document.');
        $this->assertAllInDocument($messages);
    }

    public function testEveryPasswordResetMessageIsInTheDocument(): void
    {
        $messages = [];
        foreach ([
            ['email' => ''],
            ['email' => str_repeat('a', 150) . '@x.mg'],
            ['email' => 'pas-un-email'],
        ] as $input) {
            $messages = array_merge($messages, array_values(PasswordResetValidator::validateRequest($input)['errors']));
        }

        $this->assertCount(3, array_unique($messages), 'Un message a été ajouté ou retiré : mettre à jour ce test et le document.');
        $this->assertAllInDocument($messages);
    }

    public function testThePasswordResetAnswerIsInTheDocumentWordForWord(): void
    {
        $this->assertAllInDocument([PasswordResetController::SENT_MESSAGE, PasswordResetController::CHANGED_MESSAGE]);
    }

    public function testEveryNewPasswordMessageIsInTheDocument(): void
    {
        $messages = [];
        foreach ([
            [[], 'a@b.mg'],
            [['password' => 'court', 'password_confirmation' => 'court'], 'a@b.mg'],
            [['password' => str_repeat('x', 73), 'password_confirmation' => str_repeat('x', 73)], 'a@b.mg'],
            [['password' => 'employe@papeterie.test', 'password_confirmation' => 'employe@papeterie.test'], 'employe@papeterie.test'],
            [['password' => 'NouveauMdp2026', 'password_confirmation' => 'Autre'], 'a@b.mg'],
        ] as [$input, $email]) {
            $messages = array_merge($messages, array_values(PasswordResetValidator::validateNewPassword($input, $email)['errors']));
        }

        $this->assertCount(5, array_unique($messages), 'Un message a été ajouté ou retiré : mettre à jour ce test et le document.');
        $this->assertAllInDocument($messages);
    }

    public function testEveryPasswordResetLinkMessageIsInTheDocument(): void
    {
        $constants = (new \ReflectionClass(PasswordResetController::class))->getConstants();
        $this->assertArrayHasKey('LINK_MESSAGES', $constants);
        $messages = $constants['LINK_MESSAGES'];
        $this->assertIsArray($messages);

        $this->assertCount(3, $messages, 'Un état de lien a été ajouté ou retiré : mettre à jour ce test et le document.');
        $this->assertAllInDocument(array_values($messages));
    }

    public function testTheEmailVerificationAnswersAreInTheDocumentWordForWord(): void
    {
        $this->assertAllInDocument([
            EmailVerificationController::VERIFIED_MESSAGE,
            EmailVerificationController::ALREADY_VERIFIED_MESSAGE,
            EmailVerificationController::TOO_MANY_MESSAGE,
            EmailVerificationController::TAKEN_MESSAGE,
            ProfileController::MAIL_FAILED,
        ]);
    }

    public function testEveryEmailVerificationLinkMessageIsInTheDocument(): void
    {
        $constants = (new \ReflectionClass(EmailVerificationController::class))->getConstants();
        $this->assertArrayHasKey('LINK_MESSAGES', $constants);
        $messages = $constants['LINK_MESSAGES'];
        $this->assertIsArray($messages);

        $this->assertCount(3, $messages, 'Un état de lien a été ajouté ou retiré : mettre à jour ce test et le document.');
        $this->assertAllInDocument(array_values($messages));
    }

    /**
     * Messages écrits directement dans les contrôleurs et les vues : chacun doit être à la fois dans le code et dans le document.
     *
     * @return array<string, array{string, string}>
     */
    public function controllerMessageProvider(): array
    {
        return [
            'période : dates' => ['app/Controller/DashboardController.php', 'Les deux dates doivent être des dates valides.'],
            'période : ordre' => ['app/Controller/DashboardController.php', 'La date de début doit être avant la date de fin.'],
            'période : durée' => ['app/Controller/DashboardController.php', 'La période ne peut pas dépasser '],
            'rôle : inconnu' => ['app/Controller/AccountController.php', 'Rôle inconnu.'],
            'rôle : le sien' => ['app/Controller/AccountController.php', 'Vous ne pouvez pas changer votre propre rôle.'],
            'compte : jeton' => ['app/Controller/AccountController.php', 'Le formulaire a expiré. Veuillez le renvoyer.'],
            'connexion : champs' => ['app/Controller/AuthController.php', 'Saisissez votre adresse e-mail et votre mot de passe.'],
            'connexion : identifiants' => ['app/Controller/AuthController.php', 'Adresse e-mail ou mot de passe incorrect.'],
            'connexion : jeton' => ['app/Controller/AuthController.php', 'Le formulaire a expiré. Veuillez le renvoyer.'],
            'inscription : e-mail envoyé' => ['app/Controller/AuthController.php', 'Un e-mail vient de vous être envoyé pour vérifier votre adresse (lien valable 24 heures).'],
            'inscription : e-mail non écrit' => ['app/Controller/AuthController.php', 'a pas pu être envoyé : demandez un nouveau lien depuis la page « Mon adresse e-mail ».'],
            'adresse à vérifier : page 403' => ['app/views/auth/email-required.twig', 'demande une adresse e-mail vérifiée.'],
            'adresse à vérifier : bandeau' => ['app/views/layout.twig', 'Vérifiez votre adresse e-mail'],
            'vérification : jeton' => ['app/Controller/EmailVerificationController.php', 'Le formulaire a expiré. Veuillez le renvoyer.'],
            'mot de passe oublié : jeton' => ['app/Controller/PasswordResetController.php', 'Le formulaire a expiré. Veuillez le renvoyer.'],
            'client : jeton' => ['app/Controller/CustomerController.php', 'Le formulaire a expiré. Veuillez le renvoyer.'],
            'client : suppression' => ['app/Controller/CustomerController.php', 'Le formulaire a expiré. Veuillez confirmer à nouveau.'],
            'commande : jeton' => ['app/Controller/OrderController.php', 'Le formulaire a expiré. Veuillez le renvoyer.'],
            'bandeau client' => ['app/views/customers/form.twig', 'Le formulaire contient des erreurs. Corrigez les champs signalés.'],
            'bandeau commande' => ['app/views/orders/form.twig', 'La commande contient des erreurs. Corrigez les éléments signalés.'],
        ];
    }

    /**
     * @dataProvider controllerMessageProvider
     */
    public function testControllerMessagesAreInTheCodeAndInTheDocument(string $file, string $fragment): void
    {
        $this->assertStringContainsString($fragment, $this->read($file), 'Le code ne contient plus ce message : mettre à jour le test et le document.');
        $this->assertStringContainsString($fragment, $this->read('docs/regles-validation.md'));
    }

    public function testPeriodLimitInTheDocumentIsTheOneInTheCode(): void
    {
        $this->assertStringContainsString('private const MAX_DAYS = 366;', $this->read('app/Controller/DashboardController.php'));
        $this->assertStringContainsString('La période ne peut pas dépasser 366 jours.', $this->read('docs/regles-validation.md'));
    }

    public function testNumbersInTheDocumentAreTheOnesInTheCode(): void
    {
        $document = $this->read('docs/regles-validation.md');
        $expected = [
            CustomerValidator::NAME_MAX . ' caractères au plus',
            CustomerValidator::PHONE_MAX . ' caractères au plus',
            'au moins ' . CustomerValidator::PHONE_MIN_DIGITS . ' chiffres',
            CustomerValidator::EMAIL_MAX . ' caractères au plus',
            CustomerValidator::ADDRESS_MAX . ' caractères au plus',
            OrderValidator::MAX_LINES . ' lignes au plus',
            'de 1 à ' . OrderValidator::MAX_QUANTITY,
            OrderValidator::MAX_QUANTITY . ' au plus',
            OrderFilter::SEARCH_MAX . ' caractères au plus',
        ];

        foreach ($expected as $text) {
            $this->assertStringContainsString($text, $document, 'Le document ne dit plus la même chose que le code : ' . $text);
        }
    }

    /**
     * « Serveur au moins aussi strict que le navigateur » : une limite posée dans le formulaire ne dépasse jamais celle du serveur.
     *
     * @return array<string, array{string, string, int}>
     */
    public function browserLimitProvider(): array
    {
        return [
            'nom' => ['app/views/customers/form.twig', 'name', CustomerValidator::NAME_MAX],
            'téléphone' => ['app/views/customers/form.twig', 'phone', CustomerValidator::PHONE_MAX],
            'e-mail' => ['app/views/customers/form.twig', 'email', CustomerValidator::EMAIL_MAX],
            'adresse' => ['app/views/customers/form.twig', 'address', CustomerValidator::ADDRESS_MAX],
        ];
    }

    /**
     * @dataProvider browserLimitProvider
     */
    public function testBrowserMaxlengthNeverExceedsTheServerLimit(string $view, string $field, int $serverLimit): void
    {
        $match = $this->capture('/id="' . $field . '"[^>]*maxlength="(\d+)"/', $this->read($view));

        $this->assertLessThanOrEqual($serverLimit, (int) $match[1], 'maxlength du champ ' . $field . ' au-dessus de la limite du serveur');
    }

    public function testBrowserQuantityBoundsAreTheServerBounds(): void
    {
        $match = $this->capture('/type="number" min="(\d+)" max="(\d+)"/', $this->read('app/views/orders/_line.twig'));

        $this->assertSame(1, (int) $match[1]);
        $this->assertSame(OrderValidator::MAX_QUANTITY, (int) $match[2]);
    }
}
