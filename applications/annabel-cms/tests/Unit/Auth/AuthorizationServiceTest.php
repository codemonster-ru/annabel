<?php

namespace Codemonster\Cms\Tests\Unit\Auth;

use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Contracts\AuthorizationInterface;
use PHPUnit\Framework\TestCase;

class AuthorizationServiceTest extends TestCase
{
    public function testItChecksKnownAbilitiesAndRestrictsSystemAccess(): void
    {
        require dirname(__DIR__, 3) . '/bootstrap/app.php';
        $authorization = app(AuthorizationInterface::class);
        $editor = new AuthenticatedUser(1, 'editor', 'editor@example.com', ['editor'], ['pages.update']);
        $admin = new AuthenticatedUser(2, 'admin', 'admin@example.com', ['admin'], superadministrator: true);

        self::assertTrue($authorization->allows($editor, 'pages.update'));
        self::assertTrue($authorization->denies($editor, 'pages.delete'));
        self::assertTrue($authorization->allows($admin, 'pages.delete'));
        self::assertFalse($authorization->allows($admin, 'unknown.ability'));
        self::assertFalse($authorization->allows($admin, 'pages.delete', new \stdClass()));
        self::assertFalse($authorization->allows(new AuthenticatedUser(3, 'other', 'other@example.com', ['admin']), 'modules.manage'));
        self::assertFalse($authorization->allows($admin, ''));
    }
}
