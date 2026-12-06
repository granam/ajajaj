<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api;

use Ajajaj\Api\ApiVersion;
use Ajajaj\Tests\ResponseBody;
use Ajajaj\Tests\WorkerModeWebTestCase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Routing\RouterInterface;

/**
 * The root is the API, so a person opening it in a browser is shown the API's documentation,
 * while every client asking for JSON still gets the entrypoint it always did.
 */
class ApiDocumentationAtRootTest extends WorkerModeWebTestCase
{
    private const string BROWSER_ACCEPT = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    /**
     * A media-range parameter is stripped once, here; the documentation action must not read the
     * header a second time with a library that treats it as a constraint and refuses.
     */
    #[Test]
    public function a_browser_is_shown_the_api_documentation(): void
    {
        foreach ([
            self::BROWSER_ACCEPT,
            'text/html;charset=utf-8, application/json;q=0.5',
            'text/html;level=1',
            'text/*',
            '*/*, application/vnd.ajajaj.v1+json;q=0, application/json;q=0, text/html;q=0.1',
        ] as $accept) {
            $this->client->request('GET', '/', server: ['HTTP_ACCEPT' => $accept]);
            $response = $this->client->getResponse();

            self::assertSame(200, $response->getStatusCode(), $accept);
            self::assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'), $accept);
            self::assertStringContainsString('swagger-ui', (string) $response->getContent(), $accept);
            self::assertContains('Accept', $response->getVary(), $accept);
        }
    }

    /**
     * A wildcard is answered with a served type the client did not refuse in the same header,
     * by its own name or by its range, in any spelling RFC 9110 allows for a zero.
     */
    #[Test]
    public function a_wildcard_never_brings_back_a_refused_type(): void
    {
        foreach (['text/*, text/html;q=0', 'text/*, text/html;q=0.', 'text/*, text/html;Q = 0.000'] as $accept) {
            $this->client->request('GET', '/', server: ['HTTP_ACCEPT' => $accept]);

            self::assertSame(406, $this->client->getResponse()->getStatusCode(), $accept);
            self::assertSame('/errors/api-format-not-supported', ResponseBody::json($this->client->getResponse())['type'], $accept);
        }

        $this->client->request('GET', '/', server: ['HTTP_ACCEPT' => '*/*, application/*;q=0']);
        self::assertStringStartsWith('text/html', (string) $this->client->getResponse()->headers->get('Content-Type'));
    }

    /**
     * Who left the choice to us, asked for JSON, ranked JSON above HTML, or ranked them equally
     * and wrote JSON first is an API client, and gets the entrypoint unchanged.
     */
    #[Test]
    public function an_api_client_still_gets_the_entrypoint(): void
    {
        foreach ([
            null,
            '*/*',
            'application/json',
            ApiVersion::default()->mediaType(),
            'application/json, text/html',
            'text/html;q=0.5, application/json',
            'application/*',
        ] as $accept) {
            $where = \sprintf('Accept: %s', $accept ?? '(none)');
            $this->client->request('GET', '/', server: $accept === null ? [] : ['HTTP_ACCEPT' => $accept]);
            $response = $this->client->getResponse();

            self::assertSame(200, $response->getStatusCode(), $where);
            self::assertSame(ApiVersion::default()->mediaType(), $response->headers->get('Content-Type'), $where);
            self::assertSame('ajajaj', ResponseBody::json($response)['api'], $where);
            self::assertContains('Accept', $response->getVary(), $where);
        }
    }

    /**
     * The root can now answer in HTML, so HTML is an alternative that waives a version the client
     * also named, as on any route serving the type. A wildcard still never does.
     */
    #[Test]
    public function html_waives_a_version_only_where_it_is_served(): void
    {
        foreach ([
            ['/', 'application/vnd.ajajaj.v9+json, text/html', 200],
            ['/', 'application/vnd.ajajaj.v9+json, text/html;q=0.9, */*;q=0.8', 200],
            ['/', 'application/vnd.ajajaj.v9+json, text/html;charset=utf-8', 200],
            ['/', 'application/vnd.ajajaj.v9+json, */*', 406],
            ['/products', 'application/vnd.ajajaj.v9+json, text/html', 406],
        ] as [$uri, $accept, $expected]) {
            $this->client->request('GET', $uri, server: ['HTTP_ACCEPT' => $accept]);

            self::assertSame($expected, $this->client->getResponse()->getStatusCode(), \sprintf('%s with Accept: %s', $uri, $accept));
        }
    }

    #[Test]
    public function the_catalogue_still_refuses_html(): void
    {
        $this->client->request('GET', '/products', server: ['HTTP_ACCEPT' => 'text/html']);

        self::assertSame(406, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/api-format-not-supported', ResponseBody::json($this->client->getResponse())['type']);
    }

    /**
     * Swagger UI and API Platform's own documents find the specification through this route's
     * name, so it is moved by name rather than shadowed by a second route.
     */
    #[Test]
    public function the_specification_is_served_at_openapi_and_no_longer_at_docs(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);
        self::assertSame('/openapi.{_format}', $router->getRouteCollection()->get('api_doc')?->getPath());

        $this->client->request('GET', '/openapi.json');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertArrayHasKey('openapi', ResponseBody::json($this->client->getResponse()));

        foreach (['/docs', '/docs.json'] as $uri) {
            $this->client->request('GET', $uri, server: ['HTTP_ACCEPT' => 'application/json']);
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $uri);
        }
    }

    #[Test]
    public function the_documentation_page_loads_the_moved_specification(): void
    {
        $this->client->request('GET', '/', server: ['HTTP_ACCEPT' => self::BROWSER_ACCEPT]);

        self::assertStringContainsString('/openapi', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('/docs', (string) $this->client->getResponse()->getContent());
    }
}
