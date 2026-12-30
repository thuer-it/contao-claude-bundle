<?php

declare(strict_types=1);

/*
 * Claude-Bundle: Contao als MCP-Server für Claude — lauffähig unter
 * Contao 4.13 und Contao 5.7.
 *
 * @license LGPL-3.0-or-later
 */

namespace Schachbulle\ContaoClaudeBundle\Preview;

use Contao\BackendUser;
use Contao\CoreBundle\Exception\NotFoundException;
use Contao\CoreBundle\Exception\ResponseException;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Routing\Page\PageRegistry;
use Contao\CoreBundle\Security\Authentication\FrontendPreviewAuthenticator;
use Contao\Environment;
use Contao\PageModel;
use Schachbulle\ContaoClaudeBundle\Data\ContentUrls;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Rendert eine Seite so, wie die Contao-Vorschau (preview.php) sie mit
 * „Unveröffentlichte anzeigen“ zeigt – als interne Unteranfrage, ohne HTTP.
 *
 * Wann Contao 5.7 Unveröffentlichtes zeigt, entscheidet allein
 * TokenChecker::isPreviewMode(), und zwar an der *aktuellen* Anfrage:
 *
 * 1. Attribut „_preview“ ist true (setzt sonst preview.php),
 * 2. canAccessPreview(): ein Backend-Benutzer ist angemeldet. Weil die
 *    Unteranfrage in der Frontend-Firewall liegt, liest der TokenChecker
 *    das Backend-Token dabei nicht aus dem Token-Speicher, sondern aus der
 *    Sitzung unter „_security_contao_backend“,
 * 3. hasPreviousSession(): Sitzung vorhanden und ihr Cookie gesetzt,
 * 4. die Sitzung enthält „_contao_frontend_preview“ mit showUnpublished.
 *
 * Genau das baut dieser Dienst nach: eine Sitzung nur im Speicher (kein
 * Cookie nach außen, nichts in var/sessions) mit dem Token des per OAuth
 * angemeldeten Benutzers. Symfonys Firewall läuft für Unteranfragen nicht,
 * Contaos PublishedFilter lässt mit „_preview“ auch unveröffentlichte
 * Seiten zu.
 *
 * Der Zustand der laufenden /mcp-Anfrage bleibt unberührt: Token-Speicher,
 * $GLOBALS['objPage'] und die übrigen Frontend-Globals werden vorher
 * gesichert und im finally-Block wiederhergestellt, der Adresscache von
 * Environment wird vor und nach der Unteranfrage geleert.
 */
class PageRenderer
{
	/**
	 * Merkmal der Unteranfrage. Eigene Kernel-Listener prüfen es, um nicht
	 * auf die Vorschau dieses Dienstes zu reagieren (die bestehenden
	 * reagieren ohnehin nur auf Hauptanfragen).
	 */
	public const REQUEST_ATTRIBUTE = '_contao_claude_page_preview';

	/**
	 * Sitzungsschlüssel des Backend-Tokens; TokenChecker liest ihn als
	 * „_security_“.BACKEND_FIREWALL (dort private Konstante).
	 */
	private const BACKEND_TOKEN_SESSION_KEY = '_security_contao_backend';

	/**
	 * Seitentypen, die Contao weiterleitet statt zu rendern.
	 */
	private const REDIRECT_TYPES = array('forward', 'redirect');

	/**
	 * Globals, die das Rendern einer Frontend-Seite verändert und die nach
	 * der Unteranfrage wieder den Stand der /mcp-Anfrage haben sollen.
	 */
	private const GLOBALS_TO_RESTORE = array(
		'objPage',
		'TL_LANGUAGE',
		'TL_LANG',
		'TL_HEAD',
		'TL_BODY',
		'TL_MOOTOOLS',
		'TL_JQUERY',
		'TL_USER_CSS',
		'TL_FRAMEWORK_CSS',
		'TL_JAVASCRIPT',
		'TL_CSS',
		'TL_STYLE_SHEETS',
	);

	/**
	 * @param HttpKernelInterface   $httpKernel   Führt die Unteranfrage aus
	 * @param TokenStorageInterface $tokenStorage Enthält das Token aus BackendUserLogin
	 * @param ContaoFramework       $framework    Muss gestartet sein
	 * @param ContentUrls           $urls         Bildet die Live-Adresse der Seite
	 * @param PageRegistry          $pageRegistry Weiß, welche Seitentypen eine Adresse haben
	 */
	public function __construct(
		private readonly HttpKernelInterface $httpKernel,
		private readonly TokenStorageInterface $tokenStorage,
		private readonly ContaoFramework $framework,
		private readonly ContentUrls $urls,
		private readonly PageRegistry $pageRegistry,
	) {
	}

	/**
	 * Rendert die Seite in der Vorschau.
	 *
	 * Rechte prüft dieser Dienst nicht; das erledigt das aufrufende Werkzeug
	 * vorher (TableAccess, wie bei preview_url).
	 *
	 * @param PageModel $page Die Seite aus tl_page
	 *
	 * @return RenderedPage Seite, Weiterleitung, Fehler oder „keine Adresse“
	 *
	 * @throws \LogicException Wenn kein Backend-Benutzer angemeldet ist
	 */
	public function render(PageModel $page): RenderedPage
	{
		$this->framework->initialize();

		$token = $this->tokenStorage->getToken();

		if (!$token?->getUser() instanceof BackendUser) {
			throw new \LogicException('Die Vorschau braucht einen angemeldeten Backend-Benutzer.');
		}

		if (!$this->pageRegistry->isRoutable($page)) {
			return new RenderedPage(RenderedPage::KIND_NOT_RENDERABLE, message: sprintf('Seiten vom Typ „%s“ haben keine eigene Adresse.', $page->type));
		}

		try {
			$url = $this->urls->getLiveUrl($page);
		} catch (\Throwable $exception) {
			return new RenderedPage(RenderedPage::KIND_NOT_RENDERABLE, message: 'Contao kann für die Seite keine Adresse bilden: '.($exception->getMessage() ?: 'Das Ziel fehlt oder ist nicht erreichbar.'));
		}

		// Für Weiterleitungsseiten liefert Contao gleich die Adresse des Ziels.
		// Sie zu rendern ergäbe die Zielseite oder, bei externen Zielen, ein
		// falsches 404; gemeldet wird deshalb die Weiterleitung selbst.
		if (\in_array($page->type, self::REDIRECT_TYPES, true)) {
			$status = 'temporary' === $page->redirect ? Response::HTTP_SEE_OTHER : Response::HTTP_MOVED_PERMANENTLY;

			return new RenderedPage(RenderedPage::KIND_REDIRECT, statusCode: $status, location: $url);
		}

		$request = $this->createPreviewRequest($url, serialize($token));
		$globals = self::backupGlobals();

		$this->tokenStorage->setToken(null);
		Environment::reset();

		try {
			$response = $this->handle($request);
		} finally {
			$this->tokenStorage->setToken($token);
			self::restoreGlobals($globals);
			Environment::reset();
		}

		return self::toResult($url, $response);
	}

	/**
	 * Baut die Unteranfrage mit Vorschau-Sitzung.
	 *
	 * @param string $url             Live-Adresse der Seite
	 * @param string $serializedToken Das Backend-Token, wie Symfony es in der Sitzung ablegt
	 *
	 * @return Request Die Unteranfrage
	 */
	private function createPreviewRequest(string $url, string $serializedToken): Request
	{
		$session = new Session(new MockArraySessionStorage());
		$session->set(self::BACKEND_TOKEN_SESSION_KEY, $serializedToken);
		$session->set(FrontendPreviewAuthenticator::SESSION_NAME, array('showUnpublished' => true));

		$request = Request::create($url, 'GET');
		$request->attributes->set('_preview', true);
		$request->attributes->set(self::REQUEST_ATTRIBUTE, true);
		$request->setSession($session);

		// Request::hasPreviousSession() verlangt das Cookie der Sitzung
		$request->cookies->set($session->getName(), $session->getId());

		return $request;
	}

	/**
	 * Führt die Unteranfrage aus und fängt Contaos Abbrüche selbst.
	 *
	 * Mit catch=false läuft kein kernel.exception, also auch keine
	 * Fehlerseite und keine Umwandlung durch den ExceptionConverterListener;
	 * die Ausnahmen kommen roh hier an. HttpKernel nimmt die Anfrage dabei
	 * trotzdem wieder vom RequestStack.
	 *
	 * @param Request $request Die Unteranfrage
	 *
	 * @return Response Die Antwort, bei Abbrüchen eine leere mit passendem Status
	 */
	private function handle(Request $request): Response
	{
		try {
			return $this->httpKernel->handle($request, HttpKernelInterface::SUB_REQUEST, false);
		} catch (ResponseException $exception) {
			return $exception->getResponse();
		} catch (NotFoundException $exception) {
			return new Response($exception->getMessage(), Response::HTTP_NOT_FOUND);
		} catch (HttpExceptionInterface $exception) {
			return new Response($exception->getMessage(), $exception->getStatusCode());
		} catch (AccessDeniedException $exception) {
			return new Response($exception->getMessage(), Response::HTTP_FORBIDDEN);
		} catch (AuthenticationException $exception) {
			return new Response($exception->getMessage(), Response::HTTP_UNAUTHORIZED);
		}
	}

	/**
	 * Ordnet die Antwort einer Ergebnisart zu.
	 *
	 * @param string   $url      Die aufgerufene Adresse
	 * @param Response $response Die Antwort der Unteranfrage
	 *
	 * @return RenderedPage Das Ergebnis
	 */
	private static function toResult(string $url, Response $response): RenderedPage
	{
		$status = $response->getStatusCode();
		$contentType = $response->headers->get('Content-Type');

		if ($response->isRedirection()) {
			return new RenderedPage(RenderedPage::KIND_REDIRECT, $url, $status, contentType: $contentType, location: $response->headers->get('Location'));
		}

		$content = $response->getContent();

		if ($response->isSuccessful()) {
			return new RenderedPage(RenderedPage::KIND_PAGE, $url, $status, false === $content ? null : $content, $contentType);
		}

		$message = false === $content || '' === trim(strip_tags($content)) ? Response::$statusTexts[$status] ?? 'Fehler' : trim(strip_tags($content));

		return new RenderedPage(RenderedPage::KIND_ERROR, $url, $status, contentType: $contentType, message: mb_substr($message, 0, 500));
	}

	/**
	 * Sichert die Globals; fehlende Schlüssel werden als fehlend gemerkt.
	 *
	 * @return array<string, mixed> Schlüssel => Wert, nur gesetzte Schlüssel
	 */
	private static function backupGlobals(): array
	{
		$backup = array();

		foreach (self::GLOBALS_TO_RESTORE as $key) {
			if (\array_key_exists($key, $GLOBALS)) {
				$backup[$key] = $GLOBALS[$key];
			}
		}

		return $backup;
	}

	/**
	 * Stellt die Globals wieder her und entfernt, was vorher fehlte.
	 *
	 * @param array<string, mixed> $backup Ergebnis von backupGlobals()
	 */
	private static function restoreGlobals(array $backup): void
	{
		foreach (self::GLOBALS_TO_RESTORE as $key) {
			if (\array_key_exists($key, $backup)) {
				$GLOBALS[$key] = $backup[$key];
			} else {
				unset($GLOBALS[$key]);
			}
		}
	}
}
