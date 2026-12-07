<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Identity;

use Ajajaj\Identity\Api\AccessTokenSecuritySchemeOpenApiFactory;
use Ajajaj\Tests\WorkerModeWebTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Only the wiring: the script is served by the web server, never by PHP, so this checks that the
 * page loads it and tells it where to log in. Its behaviour is checked in a browser.
 */
class SwaggerUiLoginTest extends WorkerModeWebTestCase
{
    #[Test]
    public function the_documentation_page_loads_the_login_script_with_its_targets(): void
    {
        $client = self::createClient();
        $client->request('GET', '/', server: ['HTTP_ACCEPT' => 'text/html']);
        $page = (string) $client->getResponse()->getContent();

        self::assertMatchesRegularExpression('~<script src="/swagger-ui/access-token-login\.js"[^>]*>~', $page);
        self::assertStringContainsString('data-login-url="/auth/token"', $page);
        self::assertStringContainsString(\sprintf('data-scheme="%s"', AccessTokenSecuritySchemeOpenApiFactory::NAME), $page);
        $bundleAt = \strpos($page, 'swagger-ui-bundle.js');
        $scriptAt = \strpos($page, 'access-token-login.js');
        self::assertIsInt($bundleAt);
        self::assertIsInt($scriptAt);
        self::assertLessThan($scriptAt, $bundleAt, 'The login script wraps SwaggerUIBundle, so it must load after it.');
        self::assertFileExists(\dirname(__DIR__, 2) . '/public/swagger-ui/access-token-login.js');
    }
}
