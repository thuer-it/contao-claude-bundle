<?php

declare(strict_types=1);

/*
 * Claude-Bundle: Contao als MCP-Server für Claude — lauffähig unter
 * Contao 4.13 und Contao 5.7.
 *
 * @license LGPL-3.0-or-later
 */

namespace Schachbulle\ContaoClaudeBundle\Preview;

/**
 * Ergebnis von PageRenderer::render(): was Contao für eine Seite ausgeliefert
 * hätte, gerendert in der Vorschau mit unveröffentlichten Inhalten.
 */
final class RenderedPage
{
	/**
	 * Die Seite wurde gerendert (2xx), html ist gesetzt.
	 */
	public const KIND_PAGE = 'page';

	/**
	 * Contao hat weitergeleitet (3xx), location ist gesetzt.
	 */
	public const KIND_REDIRECT = 'redirect';

	/**
	 * Contao hat mit einem Fehler geantwortet (4xx/5xx), message ist gesetzt.
	 */
	public const KIND_ERROR = 'error';

	/**
	 * Die Seite hat keine eigene Adresse (Fehlerseite, Ordner), nichts wurde
	 * gerendert.
	 */
	public const KIND_NOT_RENDERABLE = 'not_renderable';

	/**
	 * @param string      $kind        Eine der KIND_-Konstanten
	 * @param string|null $url         Die aufgerufene Live-Adresse, null bei Weiterleitungsseiten
	 * @param int|null    $statusCode  HTTP-Status der Antwort
	 * @param string|null $html        Der Rumpf der Antwort bei KIND_PAGE
	 * @param string|null $contentType Content-Type der Antwort
	 * @param string|null $location    Ziel einer Weiterleitung
	 * @param string|null $message     Erklärung bei Fehler oder fehlender Adresse
	 */
	public function __construct(
		public readonly string $kind,
		public readonly ?string $url = null,
		public readonly ?int $statusCode = null,
		public readonly ?string $html = null,
		public readonly ?string $contentType = null,
		public readonly ?string $location = null,
		public readonly ?string $message = null,
	) {
	}
}
