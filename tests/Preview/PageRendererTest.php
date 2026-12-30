<?php

declare(strict_types=1);

/*
 * Claude-Bundle: Contao als MCP-Server für Claude — lauffähig unter
 * Contao 4.13 und Contao 5.7.
 *
 * @license LGPL-3.0-or-later
 */

namespace Schachbulle\ContaoClaudeBundle\Tests\Preview;

use Contao\BackendUser;
use Contao\CoreBundle\Exception\PageNotFoundException;
use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Routing\Page\PageRegistry;
use Contao\CoreBundle\Security\Authentication\Token\TokenChecker;
use Contao\PageModel;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Schachbulle\ContaoClaudeBundle\Data\ContentUrls;
use Schachbulle\ContaoClaudeBundle\Preview\PageRenderer;
use Schachbulle\ContaoClaudeBundle\Preview\RenderedPage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolver;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\RoleVoter;
use Symfony\Component\Security\Http\FirewallMapInterface;

/**
 * Prüft, dass die Unteranfrage Contaos Vorschau auslöst und der Zustand der
 * /mcp-Anfrage danach wiederhergestellt ist – auch bei Abbrüchen.
 */
class PageRendererTest extends TestCase
{
	private RequestStack $requestStack;
	private TokenStorage $tokenStorage;
	private UsernamePasswordToken $token;

	/**
	 * @var array<string, mixed> Was der Kernel während der Unteranfrage sah
	 */
	private array $seen = array();

	protected function setUp(): void
	{
		$user = $this->createMock(BackendUser::class);
		$user->method('getRoles')->willReturn(array('ROLE_USER'));
		$user->method('getUserIdentifier')->willReturn('redakteur');
		$user->method('__serialize')->willReturn(array());

		$this->requestStack = new RequestStack();
		$this->requestStack->push(Request::create('https://example.org/mcp', 'POST'));
		$this->tokenStorage = new TokenStorage();
		$this->token = new UsernamePasswordToken($user, 'contao_backend', array('ROLE_USER'));
		$this->tokenStorage->setToken($this->token);
		$this->seen = array();

		$GLOBALS['objPage'] = 'mcp-page';
		unset($GLOBALS['TL_HEAD']);
	}

	protected function tearDown(): void
	{
		unset($GLOBALS['objPage'], $GLOBALS['TL_HEAD']);
	}

	public function testRendersWithPreviewModeAndRestoresState(): void
	{
		$result = $this->createRenderer(function (Request $request): Response {
			$checker = new TokenChecker(
				$this->requestStack,
				$this->createMock(FirewallMapInterface::class),
				$this->tokenStorage,
				new AuthenticationTrustResolver(),
				new RoleVoter(),
				$this->createMock(Connection::class),
			);

			$this->seen = array(
				'previewMode' => $checker->isPreviewMode(),
				'hasBackendUser' => $checker->hasBackendUser(),
				'token' => $this->tokenStorage->getToken(),
				'marker' => $request->attributes->get(PageRenderer::REQUEST_ATTRIBUTE),
			);

			$GLOBALS['objPage'] = 'preview-page';
			$GLOBALS['TL_HEAD'] = array('<meta>');

			return new Response('<html><body>Entwurf</body></html>', 200, array('Content-Type' => 'text/html; charset=UTF-8'));
		})->render($this->createMock(PageModel::class));

		$this->assertTrue($this->seen['previewMode']);
		$this->assertTrue($this->seen['hasBackendUser']);
		$this->assertNull($this->seen['token']);
		$this->assertTrue($this->seen['marker']);

		$this->assertSame(RenderedPage::KIND_PAGE, $result->kind);
		$this->assertSame(200, $result->statusCode);
		$this->assertSame('<html><body>Entwurf</body></html>', $result->html);
		$this->assertSame('https://example.org/entwurf', $result->url);

		$this->assertSame($this->token, $this->tokenStorage->getToken());
		$this->assertSame('mcp-page', $GLOBALS['objPage']);
		$this->assertArrayNotHasKey('TL_HEAD', $GLOBALS);
		$this->assertSame('/mcp', $this->requestStack->getCurrentRequest()?->getPathInfo());
	}

	public function testRestoresStateWhenRenderingFails(): void
	{
		$renderer = $this->createRenderer(static function (): Response {
			$GLOBALS['objPage'] = 'kaputt';

			throw new \RuntimeException('Template fehlt');
		});

		try {
			$renderer->render($this->createMock(PageModel::class));
			$this->fail('Die Ausnahme hätte durchgereicht werden müssen.');
		} catch (\RuntimeException $exception) {
			$this->assertSame('Template fehlt', $exception->getMessage());
		}

		$this->assertSame($this->token, $this->tokenStorage->getToken());
		$this->assertSame('mcp-page', $GLOBALS['objPage']);
	}

	public function testReportsRedirect(): void
	{
		$result = $this->createRenderer(static function (): Response {
			throw new RedirectResponseException('https://example.org/ziel');
		})->render($this->createMock(PageModel::class));

		$this->assertSame(RenderedPage::KIND_REDIRECT, $result->kind);
		$this->assertSame('https://example.org/ziel', $result->location);
		$this->assertGreaterThanOrEqual(300, $result->statusCode);
	}

	/**
	 * @dataProvider redirectPages
	 */
	public function testReportsRedirectPagesWithoutRenderingTheTarget(string $type, string $redirect, int $status): void
	{
		$called = false;
		$page = $this->createMock(PageModel::class);
		$page->method('__get')->willReturnMap(array(array('type', $type), array('redirect', $redirect)));

		$result = $this->createRenderer(static function () use (&$called): Response {
			$called = true;

			return new Response();
		})->render($page);

		$this->assertFalse($called);
		$this->assertSame(RenderedPage::KIND_REDIRECT, $result->kind);
		$this->assertSame('https://example.org/entwurf', $result->location);
		$this->assertSame($status, $result->statusCode);
		$this->assertNull($result->url);
	}

	/**
	 * @return iterable<string, array{string, string, int}>
	 */
	public static function redirectPages(): iterable
	{
		yield 'intern, dauerhaft' => array('forward', 'permanent', 301);
		yield 'extern, temporär' => array('redirect', 'temporary', 303);
	}

	public function testReportsNotFound(): void
	{
		$result = $this->createRenderer(static function (): Response {
			throw new PageNotFoundException('Page not found');
		})->render($this->createMock(PageModel::class));

		$this->assertSame(RenderedPage::KIND_ERROR, $result->kind);
		$this->assertSame(404, $result->statusCode);
	}

	public function testSkipsPagesWithoutRoute(): void
	{
		$called = false;
		$result = $this->createRenderer(static function () use (&$called): Response {
			$called = true;

			return new Response();
		}, false)->render($this->createMock(PageModel::class));

		$this->assertFalse($called);
		$this->assertSame(RenderedPage::KIND_NOT_RENDERABLE, $result->kind);
	}

	public function testRequiresBackendUser(): void
	{
		$this->tokenStorage->setToken(null);

		$this->expectException(\LogicException::class);

		$this->createRenderer(static fn (): Response => new Response())->render($this->createMock(PageModel::class));
	}

	/**
	 * Baut den Dienst mit einem Kernel, der wie HttpKernel den RequestStack
	 * pflegt und die Antwort aus $handler holt.
	 *
	 * @param callable(Request): Response $handler  Ersatz für das Rendern
	 * @param bool                        $routable Ergebnis von PageRegistry::isRoutable()
	 */
	private function createRenderer(callable $handler, bool $routable = true): PageRenderer
	{
		$requestStack = $this->requestStack;
		$kernel = new class($requestStack, $handler) implements HttpKernelInterface {
			/**
			 * @var callable(Request): Response
			 */
			private $handler;

			public function __construct(private readonly RequestStack $requestStack, callable $handler)
			{
				$this->handler = $handler;
			}

			public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
			{
				$this->requestStack->push($request);

				try {
					return ($this->handler)($request);
				} finally {
					$this->requestStack->pop();
				}
			}
		};

		$urls = $this->createMock(ContentUrls::class);
		$urls->method('getLiveUrl')->willReturn('https://example.org/entwurf');

		$registry = $this->createMock(PageRegistry::class);
		$registry->method('isRoutable')->willReturn($routable);

		return new PageRenderer($kernel, $this->tokenStorage, $this->createMock(ContaoFramework::class), $urls, $registry);
	}
}
