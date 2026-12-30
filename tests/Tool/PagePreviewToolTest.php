<?php

declare(strict_types=1);

/*
 * Claude-Bundle: Contao als MCP-Server für Claude — lauffähig unter
 * Contao 4.13 und Contao 5.7.
 *
 * @license LGPL-3.0-or-later
 */

namespace Schachbulle\ContaoClaudeBundle\Tests\Tool;

use Contao\PageModel;
use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\TestCase;
use Schachbulle\ContaoClaudeBundle\Data\ContentUrls;
use Schachbulle\ContaoClaudeBundle\Data\TableAccess;
use Schachbulle\ContaoClaudeBundle\Preview\PageRenderer;
use Schachbulle\ContaoClaudeBundle\Preview\RenderedPage;
use Schachbulle\ContaoClaudeBundle\Tool\PagePreviewTool;

/**
 * Prüft die Auswertung des HTML und die Rückgabe von page_preview.
 */
class PagePreviewToolTest extends TestCase
{
	private const HTML = <<<'HTML'
		<!DOCTYPE html>
		<html lang="de">
		<head>
		<meta charset="UTF-8">
		<title>Entwurf – Brauhaus</title>
		<meta name="Description" content="Kurzbeschreibung   der Seite">
		<meta name="robots" content="noindex,follow">
		<link rel="canonical" href="https://example.org/entwurf">
		<style>body{color:red}</style>
		</head>
		<body>
		<nav><h2>Navigation</h2><a href="/">Start</a></nav>
		<main id="main">
		<h1>Hauptüberschrift</h1>
		<p>Erster   Absatz mit <strong>Ümlaut</strong>.</p>
		<script>alert('x')</script>
		<h2>Zwischen
		überschrift</h2>
		<ul><li>Punkt eins</li><li>Punkt zwei</li></ul>
		<h3>Klein</h3>
		<h4>Nicht dabei</h4>
		</main>
		<footer>Impressum</footer>
		</body>
		</html>
		HTML;

	public function testSummarizesStructure(): void
	{
		$summary = PagePreviewTool::summarize(self::HTML);

		$this->assertSame('Entwurf – Brauhaus', $summary['title']);
		$this->assertSame('Kurzbeschreibung der Seite', $summary['description']);
		$this->assertSame('noindex,follow', $summary['robots']);
		$this->assertSame('https://example.org/entwurf', $summary['canonical']);
		$this->assertSame(
			array(
				array('level' => 2, 'text' => 'Navigation'),
				array('level' => 1, 'text' => 'Hauptüberschrift'),
				array('level' => 2, 'text' => 'Zwischen überschrift'),
				array('level' => 3, 'text' => 'Klein'),
			),
			$summary['headings'],
		);
		$this->assertFalse($summary['text_truncated']);
	}

	public function testMainTextIsCleaned(): void
	{
		$text = PagePreviewTool::summarize(self::HTML)['text'];

		$this->assertStringContainsString('Hauptüberschrift', $text);
		$this->assertStringContainsString('Erster Absatz mit Ümlaut.', $text);
		$this->assertStringContainsString("Punkt eins\nPunkt zwei", $text);
		$this->assertStringNotContainsString('alert', $text);
		$this->assertStringNotContainsString('Navigation', $text);
		$this->assertStringNotContainsString('Impressum', $text);
		$this->assertStringNotContainsString('color:red', $text);
	}

	public function testFallsBackToBodyWithoutMain(): void
	{
		$summary = PagePreviewTool::summarize('<html><head><title>T</title></head><body><div>Nur Body</div><footer>F</footer></body></html>');

		$this->assertSame('Nur Body', $summary['text']);
		$this->assertNull($summary['description']);
		$this->assertNull($summary['canonical']);
	}

	public function testReturnsSummaryWithMetadata(): void
	{
		$result = $this->createTool(new RenderedPage(RenderedPage::KIND_PAGE, 'https://example.org/entwurf', 200, self::HTML, 'text/html'))(5);

		$this->assertSame(5, $result['page_id']);
		$this->assertFalse($result['is_published']);
		$this->assertTrue($result['preview_mode']);
		$this->assertSame('page', $result['kind']);
		$this->assertSame('Hauptüberschrift', $result['summary']['headings'][1]['text']);
		$this->assertArrayNotHasKey('html', $result);
	}

	public function testTruncatesHtml(): void
	{
		$html = str_repeat('ä', PagePreviewTool::MAX_HTML + 10);
		$result = $this->createTool(new RenderedPage(RenderedPage::KIND_PAGE, 'https://example.org/', 200, $html))(5, 'html');

		$this->assertTrue($result['truncated']);
		$this->assertSame(PagePreviewTool::MAX_HTML, mb_strlen($result['html']));
		$this->assertArrayHasKey('message', $result);
	}

	public function testReportsRedirect(): void
	{
		$result = $this->createTool(new RenderedPage(RenderedPage::KIND_REDIRECT, 'https://example.org/', 302, location: 'https://example.org/start'))(5);

		$this->assertSame('redirect', $result['kind']);
		$this->assertSame('https://example.org/start', $result['location']);
		$this->assertArrayNotHasKey('summary', $result);
	}

	public function testRejectsForeignPage(): void
	{
		$this->expectException(ToolCallException::class);

		$this->createTool(new RenderedPage(RenderedPage::KIND_PAGE), false)(5);
	}

	public function testRejectsUnknownMode(): void
	{
		$this->expectException(ToolCallException::class);

		$this->createTool(new RenderedPage(RenderedPage::KIND_PAGE))(5, 'pdf');
	}

	public function testWrapsRenderErrors(): void
	{
		$renderer = $this->createMock(PageRenderer::class);
		$renderer->method('render')->willThrowException(new \RuntimeException('Template fehlt'));

		$this->expectException(ToolCallException::class);
		$this->expectExceptionMessage('Template fehlt');

		(new PagePreviewTool($this->createTableAccess(true), $this->createUrls(), $renderer))(5);
	}

	private function createTool(RenderedPage $rendered, bool $readable = true): PagePreviewTool
	{
		$renderer = $this->createMock(PageRenderer::class);
		$renderer->method('render')->willReturn($rendered);

		return new PagePreviewTool($this->createTableAccess($readable), $this->createUrls(), $renderer);
	}

	private function createTableAccess(bool $readable): TableAccess
	{
		$tableAccess = $this->createMock(TableAccess::class);
		$tableAccess->method('canReadRow')->willReturn($readable);

		return $tableAccess;
	}

	private function createUrls(): ContentUrls
	{
		$page = $this->createMock(PageModel::class);
		$page->method('__get')->willReturnMap(array(
			array('title', 'Entwurf'),
			array('type', 'regular'),
			array('isPublic', false),
			array('rootIsPublic', true),
		));

		$urls = $this->createMock(ContentUrls::class);
		$urls->method('findModel')->willReturn($page);

		return $urls;
	}
}
