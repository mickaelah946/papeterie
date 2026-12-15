<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\AuditLog;
use flight\database\SimplePdo;
use InvalidArgumentException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AuditLogTest extends TestCase
{
    /** @var SimplePdo&MockObject */
    private $db;

    protected function setUp(): void
    {
        $this->db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['insert'])
            ->getMock();
    }

    public function testRecordWritesOneLineWithTheValuesGiven(): void
    {
        $this->db->expects($this->once())
            ->method('insert')
            ->with('audit_log', [
                'user_id' => 1,
                'action' => 'role_changed',
                'target_type' => 'user',
                'target_id' => 3,
                'detail' => 'Compte « Employe Test » : de « utilisateur » à « gestionnaire »',
            ]);

        (new AuditLog($this->db))->record(
            AuditLog::ROLE_CHANGED,
            1,
            AuditLog::TARGET_USER,
            3,
            'Compte « Employe Test » : de « utilisateur » à « gestionnaire »'
        );
    }

    public function testAFailedLoginHasNoPersonAndMayHaveNoTarget(): void
    {
        $this->db->expects($this->once())
            ->method('insert')
            ->with('audit_log', [
                'user_id' => null,
                'action' => 'login_failed',
                'target_type' => null,
                'target_id' => null,
                'detail' => null,
            ]);

        (new AuditLog($this->db))->record(AuditLog::LOGIN_FAILED, null);
    }

    public function testTheDetailIsCutAtTheMaximumLength(): void
    {
        $this->db->expects($this->once())
            ->method('insert')
            ->with('audit_log', $this->callback(static function (array $row): bool {
                return is_string($row['detail']) && mb_strlen($row['detail']) === AuditLog::DETAIL_MAX;
            }));

        // Des lettres accentuées : la coupure se fait en caractères, pas en octets.
        (new AuditLog($this->db))->record(AuditLog::DELETE_SOFT, 2, AuditLog::TARGET_CUSTOMER, 4, str_repeat('é', 500));
    }

    public function testAnUnknownActionIsRefusedAndNothingIsWritten(): void
    {
        $this->db->expects($this->never())->method('insert');

        $this->expectException(InvalidArgumentException::class);

        (new AuditLog($this->db))->record('mot_de_passe_change', 1);
    }

    public function testAnUnknownTargetIsRefusedAndNothingIsWritten(): void
    {
        $this->db->expects($this->never())->method('insert');

        $this->expectException(InvalidArgumentException::class);

        (new AuditLog($this->db))->record(AuditLog::DELETE_HARD, 1, 'table_secrete', 5);
    }

    public function testEveryActionAndEveryTargetHasATextForTheScreen(): void
    {
        foreach (AuditLog::ACTIONS as $action => $label) {
            $this->assertNotSame('', $label, $action);
        }
        foreach (AuditLog::TARGETS as $target => $label) {
            $this->assertNotSame('', $label, $target);
        }
    }
}
