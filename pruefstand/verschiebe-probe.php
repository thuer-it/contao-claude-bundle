<?php

declare(strict_types=1);

/*
 * Claude-Bundle: Contao als MCP-Server für Claude — lauffähig unter
 * Contao 5.3 und Contao 5.7.
 *
 * @license LGPL-3.0-or-later
 */

/*
 * Prüft entity_move und entity_duplicate direkt in der Datenbank.
 *
 * Aufruf:
 * php pruefstand/verschiebe-probe.php http://127.0.0.1:8160/mcp pruefstand/zugang-57.local.md contao_test_57
 * php pruefstand/verschiebe-probe.php http://127.0.0.1:8160/mcp pruefstand/zugang-57-redakteur.local.md contao_test_57 redakteur
 *
 * Voraussetzungen: testdaten.php ist gelaufen, Schreiben ist freigegeben.
 * Der erste Aufruf braucht einen Administrator, der zweite claude-redakteur.
 * Alles hängt unter einer eigenen Startseite „Claude-Test Verschieben“ und
 * einem eigenen Archiv und wird am Ende direkt wieder entfernt.
 *
 * Hat tl_content die Spalte pct_customelement (PCT CustomElements oder ein
 * nachgestelltes DCA-Feld), wird auch deren Mitkopieren geprüft.
 */

[, $url, $noteFile, $database, $mode] = $argv + array(null, null, null, null, 'admin');

if (null === $url || null === $noteFile || null === $database || !preg_match('/^Schlüssel: (\S+)$/m', (string) file_get_contents($noteFile), $match)) {
	fwrite(STDERR, "Aufruf: verschiebe-probe.php <url> <zugang-datei> <datenbank> [redakteur]\n");

	exit(1);
}

require __DIR__.'/mcp-client.inc.php';

$client = new ProbeClient($url, $match[1]);
$pdo = new PDO('mysql:host=127.0.0.1;dbname='.$database.';charset=utf8mb4', 'root', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$hasCustomElements = false !== $pdo->query("SHOW COLUMNS FROM tl_content LIKE 'pct_customelement'")->fetch();
$tables = array('tl_theme', 'tl_layout', 'tl_page', 'tl_article', 'tl_content', 'tl_news_archive', 'tl_news', 'tl_form', 'tl_form_field', 'tl_newsletter_channel', 'tl_newsletter', 'tl_newsletter_recipients');
$before = array();

foreach ($tables as $table) {
	$before[$table] = (int) $pdo->query("SELECT COALESCE(MAX(id), 0) FROM $table")->fetchColumn();
}

/**
 * Legt eine Zeile an.
 *
 * @param string               $table Tabelle
 * @param array<string, mixed> $data  Spalten
 *
 * @return int Die ID
 */
function insert(string $table, array $data): int
{
	global $pdo;

	$data += array('tstamp' => time());
	$pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', array_map(static fn (string $c): string => '`'.$c.'`', array_keys($data))), implode(', ', array_fill(0, count($data), '?'))))->execute(array_values($data));

	return (int) $pdo->lastInsertId();
}

/**
 * Liefert die IDs unter einem Elterndatensatz in ihrer Reihenfolge.
 *
 * @param string      $table  Tabelle
 * @param int         $pid    Elterndatensatz
 * @param string|null $ptable Elterntabelle bei tl_content
 *
 * @return list<int> Die IDs
 */
function order(string $table, int $pid, ?string $ptable = null): array
{
	global $pdo;

	return array_map('intval', $pdo->query("SELECT id FROM $table WHERE pid = $pid".(null === $ptable ? '' : " AND ptable = '$ptable'").' ORDER BY sorting, id')->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Liest eine Zeile.
 *
 * @param string $table Tabelle
 * @param int    $id    ID
 *
 * @return array<string, mixed> Die Zeile, leer wenn es sie nicht gibt
 */
function row(string $table, int $id): array
{
	global $pdo;

	return $pdo->query("SELECT * FROM $table WHERE id = $id")->fetch() ?: array();
}

/**
 * Legt ein Textelement an.
 *
 * @param int    $pid     Elterndatensatz
 * @param int    $sorting Position
 * @param string $ptable  Elterntabelle
 * @param array<string, mixed> $data Weitere Spalten
 *
 * @return int Die ID
 */
function element(int $pid, int $sorting, string $ptable = 'tl_article', array $data = array()): int
{
	return insert('tl_content', $data + array('pid' => $pid, 'ptable' => $ptable, 'sorting' => $sorting, 'type' => 'text', 'text' => '<p>Claude-Test '.$sorting.'</p>'));
}

$group = $pdo->query("SELECT * FROM tl_user_group WHERE name = 'Claude-Test Redaktion'")->fetch();
// Artikel erlaubt Contao nur auf Seiten, deren Layout eine Artikelspalte hat
$theme = insert('tl_theme', array('name' => 'Claude-Test Theme'));
$layout = insert('tl_layout', array('pid' => $theme, 'name' => 'Claude-Test Layout', 'modules' => serialize(array(array('mod' => '0', 'col' => 'main', 'enable' => '1')))));
$root = insert('tl_page', array('includeLayout' => 1, 'layout' => $layout, 'pid' => 0, 'sorting' => 900000, 'title' => 'Claude-Test Verschieben', 'alias' => 'claude-test-root', 'type' => 'root', 'language' => 'xx', 'dns' => 'claude-test.invalid', 'fallback' => 1, 'published' => 1));
$page = insert('tl_page', array('pid' => $root, 'sorting' => 128, 'title' => 'Claude-Test A', 'alias' => 'claude-test-a', 'type' => 'regular', 'published' => 1));
$sub = insert('tl_page', array('pid' => $page, 'sorting' => 128, 'title' => 'Claude-Test A1', 'alias' => 'claude-test-a1', 'type' => 'regular', 'published' => 1));
$pageB = insert('tl_page', array('pid' => $root, 'sorting' => 256, 'title' => 'Claude-Test B', 'alias' => 'claude-test-b', 'type' => 'regular', 'published' => 1));
$article = insert('tl_article', array('pid' => $page, 'sorting' => 128, 'title' => 'Claude-Test Artikel', 'alias' => 'claude-test-artikel', 'inColumn' => 'main', 'published' => 1));
$hidden = insert('tl_article', array('pid' => $page, 'sorting' => 256, 'title' => 'Claude-Test Versteckt', 'alias' => 'claude-test-versteckt', 'inColumn' => 'main', 'published' => 0));
$articleB = insert('tl_article', array('pid' => $pageB, 'sorting' => 128, 'title' => 'Claude-Test Artikel B', 'alias' => 'claude-test-artikel-b', 'inColumn' => 'main', 'published' => 1));
$subArticle = insert('tl_article', array('pid' => $sub, 'sorting' => 128, 'title' => 'Claude-Test Artikel A1', 'alias' => 'claude-test-artikel-a1', 'inColumn' => 'main', 'published' => 1));
element($subArticle, 128);
[$a, $b, $c] = array(element($article, 128), element($article, 256), element($article, 384));

try {
	$client->connect();

	if ('redakteur' === $mode) {
		$rights = array(
			'modules' => serialize(array('article', 'news')),
			'pagemounts' => serialize(array($page)),
			'alexf' => serialize(array('tl_content::type', 'tl_content::text')),
			'elements' => serialize(array('text')),
			'alpty' => serialize(array()),
			'cud' => serialize(array('tl_content::update')),
		);
		$columns = array_flip($pdo->query('SHOW COLUMNS FROM tl_user_group')->fetchAll(PDO::FETCH_COLUMN));
		$hasCud = isset($columns['cud']);
		$rights = array_intersect_key($rights, $columns);
		$pdo->prepare('UPDATE tl_user_group SET '.implode(' = ?, ', array_keys($rights)).' = ? WHERE id = ?')->execute(array_merge(array_values($rights), array($group['id'])));
		// Rechte auf die Seite: Artikel bearbeiten und sortieren
		$pdo->exec("UPDATE tl_page SET includeChmod = 1, cuser = 0, cgroup = {$group['id']}, chmod = '".serialize(array('g4', 'g5', 'g6', 'g1', 'g2', 'g3'))."' WHERE id IN ($page, $pageB)");

		// Ohne freigegebenen Seitentyp verweigert der Voter schon das Lesen; das darf nicht als Erfolg ankommen
		$r = $client->call('entity_move', array('table' => 'tl_content', 'id' => $c, 'position' => 'start'));
		check($r['error'] && order('tl_content', $article, 'tl_article') === array($a, $b, $c), 'Redakteur: ohne Seitentyp-Freigabe abgewiesen', $r['text']);
		$pdo->prepare('UPDATE tl_user_group SET alpty = ? WHERE id = ?')->execute(array(serialize(array('regular')), $group['id']));

		$r = $client->call('entity_move', array('table' => 'tl_content', 'id' => $c, 'position' => 'start'));
		check(!$r['error'] && order('tl_content', $article, 'tl_article') === array($c, $a, $b), 'Redakteur: umsortieren im freigegebenen Artikel', $r['error'] ? $r['text'] : json_encode(array($r['data']['to'], order('tl_content', $article, 'tl_article'), array($c, $a, $b))));

		$r = $client->call('entity_move', array('table' => 'tl_content', 'id' => $c, 'parentId' => $articleB));
		check($r['error'] && $article === (int) row('tl_content', $c)['pid'], 'Redakteur: Ziel auf fremder Seite abgewiesen', $r['text']);

		$foreign = element($articleB, 128);
		$r = $client->call('entity_move', array('table' => 'tl_content', 'id' => $foreign, 'afterId' => $a));
		check($r['error'], 'Redakteur: Quelle auf fremder Seite abgewiesen', $r['text']);

		$r = $client->call('entity_duplicate', array('table' => 'tl_content', 'id' => $foreign, 'parentId' => $article));
		check($r['error'], 'Redakteur: fremdes Original kopieren abgewiesen', $r['text']);

		if ($hasCud) {
			$r = $client->call('entity_duplicate', array('table' => 'tl_content', 'id' => $a));
			check($r['error'] && str_contains($r['text'], 'Tabellenrecht'), 'Redakteur: kopieren ohne Tabellenrecht „Anlegen“ abgewiesen', $r['text']);
			$pdo->prepare('UPDATE tl_user_group SET cud = ? WHERE id = ?')->execute(array(serialize(array('tl_content::update', 'tl_content::create')), $group['id']));
		}

		$r = $client->call('entity_duplicate', array('table' => 'tl_content', 'id' => $a, 'values' => array('text' => '<p>Kopie</p>')));
		check(!$r['error'] && 1 === (int) (row('tl_content', (int) ($r['data']['id'] ?? 0))['invisible'] ?? 0), 'Redakteur: kopieren im freigegebenen Artikel', $r['error'] ? $r['text'] : '');

		$r = $client->call('entity_duplicate', array('table' => 'tl_content', 'id' => $a, 'values' => array('cssID' => array('x', 'y'))));
		check($r['error'] && str_contains($r['text'], 'Feldfreigabe'), 'Redakteur: values ohne Feldfreigabe abgewiesen', $r['text']);

		$r = $client->call('entity_move', array('table' => 'tl_page', 'id' => $sub, 'parentId' => $root));
		check($r['error'], 'Redakteur: Seite ohne Modul verschieben abgewiesen', $r['text']);

		$element = insert('tl_content', array('pid' => $article, 'ptable' => 'tl_article', 'sorting' => 900, 'type' => 'html', 'html' => 'x'));
		$r = $client->call('entity_duplicate', array('table' => 'tl_content', 'id' => $element));
		check($r['error'], 'Redakteur: nicht freigegebenen Elementtyp kopieren abgewiesen', $r['text']);

		return;
	}

	echo "Verschieben\n";
	$r = $client->call('entity_move', array('table' => 'tl_content', 'id' => $c, 'beforeId' => $b));
	check(!$r['error'] && order('tl_content', $article, 'tl_article') === array($a, $c, $b), 'beforeId', $r['error'] ? $r['text'] : '');
	check(($r['data']['from']['afterId'] ?? null) === $b && 2 === ($r['data']['to']['index'] ?? null), 'from und to nennen die Plätze', json_encode(array($r['data']['from'] ?? null, $r['data']['to'] ?? null)));

	$r = $client->call('entity_move', array('table' => 'tl_content', 'id' => $c, 'afterId' => $b));
	check(!$r['error'] && order('tl_content', $article, 'tl_article') === array($a, $b, $c), 'afterId', $r['error'] ? $r['text'] : '');

	$r = $client->call('entity_move', array('table' => 'tl_content', 'id' => $b, 'position' => 'start'));
	check(!$r['error'] && order('tl_content', $article, 'tl_article') === array($b, $a, $c), 'position start', $r['error'] ? $r['text'] : '');

	$r = $client->call('entity_move', array('table' => 'tl_content', 'id' => $b, 'beforeId' => $a));
	check(!$r['error'] && order('tl_content', $article, 'tl_article') === array($b, $a, $c), 'vor das erste andere: bleibt vorn', $r['error'] ? $r['text'] : '');

	$r = $client->call('entity_move', array('table' => 'tl_content', 'id' => $b, 'position' => 'end'));
	check(!$r['error'] && order('tl_content', $article, 'tl_article') === array($a, $c, $b), 'position end', $r['error'] ? $r['text'] : '');

	$pdo->exec("UPDATE tl_content SET sorting = 128 WHERE id IN ($a, $b, $c)");
	$r = $client->call('entity_move', array('table' => 'tl_content', 'id' => $c, 'afterId' => $a));
	check(!$r['error'] && order('tl_content', $article, 'tl_article') === array($a, $c, $b), 'gleiche sorting-Werte: trotzdem direkt dahinter', $r['error'] ? $r['text'] : '');

	$pdo->exec("UPDATE tl_content SET sorting = id - $a + 1 WHERE id IN ($a, $b, $c)");
	$r = $client->call('entity_move', array('table' => 'tl_content', 'id' => $c, 'beforeId' => $b));
	check(!$r['error'] && order('tl_content', $article, 'tl_article') === array($a, $c, $b), 'keine Lücke in sorting: neu nummeriert', $r['error'] ? $r['text'] : '');

	$r = $client->call('entity_move', array('table' => 'tl_content', 'id' => $c, 'parentId' => $articleB));
	check(!$r['error'] && $articleB === (int) row('tl_content', $c)['pid'], 'in einen anderen Artikel', $r['error'] ? $r['text'] : '');

	$archive = insert('tl_news_archive', array('title' => 'Claude-Test Archiv', 'jumpTo' => $page));
	$archiveB = insert('tl_news_archive', array('title' => 'Claude-Test Archiv B', 'jumpTo' => $page));
	$news = insert('tl_news', array('pid' => $archive, 'headline' => 'Claude-Test N', 'alias' => 'claude-test-n', 'author' => 1, 'date' => 1700000000, 'time' => 1700000000, 'published' => 1));
	$inNews = element($news, 128, 'tl_news');

	$r = $client->call('entity_move', array('table' => 'tl_content', 'id' => $c, 'parentTable' => 'tl_news', 'parentId' => $news, 'position' => 'start'));
	check(!$r['error'] && order('tl_content', $news, 'tl_news') === array($c, $inNews), 'vom Artikel in eine Nachricht (ptable wechselt)', $r['error'] ? $r['text'] : '');

	$r = $client->call('entity_move', array('table' => 'tl_content', 'id' => $c, 'afterId' => $a));
	check(!$r['error'] && order('tl_content', $article, 'tl_article') === array($a, $c, $b), 'zurück über afterId ohne parentId', $r['error'] ? $r['text'] : '');

	$r = $client->call('entity_move', array('table' => 'tl_news', 'id' => $news, 'parentId' => $archiveB));
	check(!$r['error'] && $archiveB === (int) row('tl_news', $news)['pid'], 'Nachricht in ein anderes Archiv', $r['error'] ? $r['text'] : '');

	$r = $client->call('entity_move', array('table' => 'tl_news', 'id' => $news, 'position' => 'start'));
	check($r['error'] && str_contains($r['text'], 'keine eigene Reihenfolge'), 'Nachricht umsortieren abgewiesen', $r['text']);

	$r = $client->call('entity_move', array('table' => 'tl_page', 'id' => $page, 'parentId' => $sub));
	check($r['error'] && str_contains($r['text'], 'Unterbaum'), 'Seite in den eigenen Unterbaum abgewiesen', $r['text']);

	$r = $client->call('entity_move', array('table' => 'tl_page', 'id' => $sub, 'parentId' => 0));
	check($r['error'] && $page === (int) row('tl_page', $sub)['pid'], 'normale Seite auf oberste Ebene abgewiesen', $r['text']);

	$r = $client->call('entity_move', array('table' => 'tl_page', 'id' => $sub, 'parentId' => $pageB));
	check(!$r['error'] && $pageB === (int) row('tl_page', $sub)['pid'] && $sub === (int) row('tl_article', $subArticle)['pid'], 'Seite unter eine andere, Artikel bleibt daran', $r['error'] ? $r['text'] : '');
	$client->call('entity_move', array('table' => 'tl_page', 'id' => $sub, 'parentId' => $page));

	$r = $client->call('entity_move', array('table' => 'tl_article', 'id' => $hidden, 'beforeId' => $article));
	check(!$r['error'] && order('tl_article', $page) === array($hidden, $article), 'Artikel umsortieren', $r['error'] ? $r['text'] : '');

	foreach (array(
		'ohne Ziel' => array('id' => $a),
		'hinter sich selbst' => array('id' => $a, 'afterId' => $a),
		'afterId und beforeId' => array('id' => $a, 'afterId' => $b, 'beforeId' => $c),
		'position ohne Bezug' => array('id' => $a, 'position' => 'after'),
		'Bezug in anderem Elterndatensatz' => array('id' => $a, 'afterId' => $b, 'parentId' => $articleB),
		'parentTable ohne parentId' => array('id' => $a, 'parentTable' => 'tl_news'),
		'unbekannte ID' => array('id' => 99999999, 'position' => 'end'),
	) as $label => $arguments) {
		$r = $client->call('entity_move', $arguments + array('table' => 'tl_content'));
		check($r['error'] && !str_contains($r['text'], 'Interner Fehler'), $label.' abgewiesen', $r['text']);
	}

	$public = element($hidden, 128);
	$r = $client->call('entity_move', array('table' => 'tl_content', 'id' => $public, 'parentId' => $article));
	$published = $article === (int) row('tl_content', $public)['pid'];
	check($published ? isset($r['data']['hint']) : str_contains($r['text'], 'Veröffentlichen ist für Claude nicht freigegeben'), 'aus verstecktem in sichtbaren Artikel: '.($published ? 'Hinweis' : 'abgewiesen'), $published ? $r['data']['hint'] : $r['text']);
	$pdo->exec("DELETE FROM tl_content WHERE id = $public");

	echo "Verschachtelte Elemente\n";
	$outer = insert('tl_content', array('pid' => $article, 'ptable' => 'tl_article', 'sorting' => 5000, 'type' => 'element_group'));
	$inner = insert('tl_content', array('pid' => $outer, 'ptable' => 'tl_content', 'sorting' => 128, 'type' => 'element_group'));
	$leaf = element($inner, 128, 'tl_content');

	$r = $client->call('entity_move', array('table' => 'tl_content', 'id' => $a, 'parentTable' => 'tl_content', 'parentId' => $inner));
	check(!$r['error'] && order('tl_content', $inner, 'tl_content') === array($leaf, $a), 'in ein verschachteltes Element', $r['error'] ? $r['text'] : '');

	$r = $client->call('entity_move', array('table' => 'tl_content', 'id' => $outer, 'parentTable' => 'tl_content', 'parentId' => $inner));
	check($r['error'] && str_contains($r['text'], 'Unterbaum'), 'Element in sich selbst abgewiesen', $r['text']);

	$r = $client->call('entity_move', array('table' => 'tl_content', 'id' => $b, 'parentTable' => 'tl_content', 'parentId' => $c));
	check($r['error'], 'in ein Element ohne Verschachtelung abgewiesen', $r['text']);

	$r = $client->call('entity_move', array('table' => 'tl_content', 'id' => $a, 'beforeId' => $c));
	check(!$r['error'] && array($a, $c) === array_slice(order('tl_content', $article, 'tl_article'), 0, 2), 'wieder heraus', $r['error'] ? $r['text'] : '');

	$r = $client->call('entity_duplicate', array('table' => 'tl_content', 'id' => $outer));
	$copy = (int) ($r['data']['id'] ?? 0);
	$copyInner = order('tl_content', $copy, 'tl_content');
	check(!$r['error'] && 3 === ($r['data']['copied']['tl_content'] ?? 0) && 1 === count($copyInner) && 1 === count(order('tl_content', $copyInner[0], 'tl_content')), 'Gruppe mit zwei Ebenen kopieren', $r['error'] ? $r['text'] : json_encode($r['data']['copied']));
	check(1 === (int) (row('tl_content', $copy)['invisible'] ?? 0) && 0 === (int) row('tl_content', $copyInner[0])['invisible'], 'Kopie versteckt, Kinder behalten ihren Zustand');

	echo "Kopieren\n";
	$r = $client->call('entity_duplicate', array('table' => 'tl_content', 'id' => $a, 'values' => array('text' => '<p>Neuer Text</p>')));
	$copy = (int) ($r['data']['id'] ?? 0);
	check(!$r['error'] && '<p>Neuer Text</p>' === (row('tl_content', $copy)['text'] ?? '') && 1 === (int) row('tl_content', $copy)['invisible'] && array($a, $copy) === array_slice(order('tl_content', $article, 'tl_article'), 0, 2), 'Element mit values, versteckt, direkt dahinter', $r['error'] ? $r['text'] : '');

	$r = $client->call('entity_duplicate', array('table' => 'tl_content', 'id' => $a, 'parentTable' => 'tl_news', 'parentId' => $news));
	check(!$r['error'] && in_array((int) $r['data']['id'], order('tl_content', $news, 'tl_news'), true), 'Element in eine Nachricht kopieren', $r['error'] ? $r['text'] : '');

	$r = $client->call('entity_duplicate', array('table' => 'tl_content', 'id' => $a, 'beforeId' => $a));
	check(!$r['error'] && (int) $r['data']['id'] === order('tl_content', $article, 'tl_article')[0], 'vor das Original kopieren', $r['error'] ? $r['text'] : '');

	$count = count(order('tl_content', $article, 'tl_article'));
	$r = $client->call('entity_duplicate', array('table' => 'tl_content', 'id' => $a, 'values' => array('text' => '')));
	check($r['error'] && $count === count(order('tl_content', $article, 'tl_article')), 'leeres Pflichtfeld: nichts bleibt zurück', $r['text']);

	$r = $client->call('entity_duplicate', array('table' => 'tl_content', 'id' => $a, 'values' => array('invisible' => false)));
	check($r['error'] && str_contains($r['text'], 'publish_toggle'), 'Sichtbarkeit in values abgewiesen', $r['text']);

	if ($hasCustomElements) {
		$content = serialize(array('claude-test' => array('wert' => 'Inhalt äöü')));
		$pdo->prepare('UPDATE tl_content SET pct_customelement = ? WHERE id IN (?, ?)')->execute(array($content, $b, $leaf));
		$r = $client->call('entity_duplicate', array('table' => 'tl_content', 'id' => $b));
		check(!$r['error'] && $content === row('tl_content', (int) $r['data']['id'])['pct_customelement'], 'CustomElement-Inhalt wandert mit', $r['error'] ? $r['text'] : ($r['data']['hint'] ?? ''));
		$r = $client->call('entity_duplicate', array('table' => 'tl_content', 'id' => $b, 'values' => array('text' => '<p>CE</p>')));
		check(!$r['error'] && $content === row('tl_content', (int) $r['data']['id'])['pct_customelement'], 'auch mit geänderten Feldern', $r['error'] ? $r['text'] : '');
	}

	$source = count(order('tl_content', $article, 'tl_article'));
	$r = $client->call('entity_duplicate', array('table' => 'tl_article', 'id' => $article, 'values' => array('title' => 'Claude-Test Kopie')));
	$copy = (int) ($r['data']['id'] ?? 0);
	$copyRow = row('tl_article', $copy);
	check(!$r['error'] && $source === count(order('tl_content', $copy, 'tl_article')) && 'Claude-Test Kopie' === $copyRow['title'] && !$copyRow['published'], 'Artikel mit allen Elementen', $r['error'] ? $r['text'] : json_encode($r['data']['copied']));
	check('' !== ($copyRow['alias'] ?? '') && 'claude-test-artikel' !== $copyRow['alias'], 'Artikel bekommt eigenen Alias', (string) ($copyRow['alias'] ?? ''));

	if ($hasCustomElements) {
		$with = static fn (int $id): int => (int) $pdo->query("SELECT COUNT(*) FROM tl_content WHERE pid = $id AND ptable = 'tl_article' AND pct_customelement != ''")->fetchColumn();
		check($with($article) > 0 && $with($article) === $with($copy), 'CustomElements im kopierten Artikel behalten ihren Inhalt', (string) $with($copy));
	}

	$r = $client->call('entity_duplicate', array('table' => 'tl_news', 'id' => $news, 'values' => array('headline' => 'Claude-Test N Kopie')));
	$copyRow = row('tl_news', (int) ($r['data']['id'] ?? 0));
	check(!$r['error'] && !$copyRow['published'] && 'claude-test-n-kopie' === $copyRow['alias'] && ($r['data']['copied']['tl_content'] ?? 0) > 0, 'Nachricht mit Elementen, Alias aus neuem Titel', $r['error'] ? $r['text'] : json_encode($r['data']['copied']));

	$r = $client->call('entity_duplicate', array('table' => 'tl_news_archive', 'id' => $archiveB, 'dryRun' => true));
	$archives = (int) $pdo->query('SELECT COUNT(*) FROM tl_news_archive')->fetchColumn();
	check(!$r['error'] && 2 === $r['data']['copied']['tl_news'], 'Archiv: dryRun zählt', $r['error'] ? $r['text'] : json_encode($r['data']['copied']));

	$r = $client->call('entity_duplicate', array('table' => 'tl_news_archive', 'id' => $archiveB, 'values' => array('title' => 'Claude-Test Archiv C')));
	check(!$r['error'] && $archives + 1 === (int) $pdo->query('SELECT COUNT(*) FROM tl_news_archive')->fetchColumn() && 0 === (int) $pdo->query('SELECT COUNT(*) FROM tl_news WHERE published = 1 AND pid = '.(int) $r['data']['id'])->fetchColumn(), 'Archiv kopiert, Nachrichten unveröffentlicht', $r['error'] ? $r['text'] : json_encode($r['data']['copied']));

	$r = $client->call('entity_duplicate', array('table' => 'tl_page', 'id' => $page, 'values' => array('title' => 'Claude-Test A Kopie')));
	$copyRow = row('tl_page', (int) ($r['data']['id'] ?? 0));
	check(!$r['error'] && !$copyRow['published'] && 1 === ($r['data']['copied']['tl_page'] ?? 0) && 'claude-test-a' !== $copyRow['alias'] && '' !== $copyRow['alias'], 'Seite ohne Unterseiten', $r['error'] ? $r['text'] : json_encode($r['data']['copied']).' '.$copyRow['alias']);

	$r = $client->call('entity_duplicate', array('table' => 'tl_page', 'id' => $page, 'withSubpages' => true, 'parentId' => $pageB));
	$copy = (int) ($r['data']['id'] ?? 0);
	check(!$r['error'] && 2 === ($r['data']['copied']['tl_page'] ?? 0) && 1 === count(order('tl_page', $copy)) && 0 === (int) $pdo->query("SELECT COUNT(*) FROM tl_page WHERE published = 1 AND (id = $copy OR pid = $copy)")->fetchColumn(), 'Seite mit Unterseiten, alles unveröffentlicht', $r['error'] ? $r['text'] : json_encode($r['data']['copied']));

	$r = $client->call('entity_duplicate', array('table' => 'tl_page', 'id' => $page, 'withSubpages' => true, 'parentId' => $sub));
	check($r['error'] && str_contains($r['text'], 'Unterbaum'), 'Seite mit Unterseiten in sich selbst abgewiesen', $r['text']);

	$r = $client->call('entity_duplicate', array('table' => 'tl_page', 'id' => $root, 'values' => array('title' => 'Claude-Test Start 2')));
	$copyRow = row('tl_page', (int) ($r['data']['id'] ?? 0));
	check(!$r['error'] ? !$copyRow['fallback'] && !$copyRow['published'] : !str_contains($r['text'], 'Interner Fehler'), 'Startseite: kein zweiter Sprachen-Fallback', $r['error'] ? $r['text'] : '');

	$form = insert('tl_form', array('title' => 'Claude-Test Formular', 'alias' => 'claude-test-form'));
	insert('tl_form_field', array('pid' => $form, 'sorting' => 128, 'type' => 'text', 'name' => 'x', 'label' => 'X'));
	$r = $client->call('entity_duplicate', array('table' => 'tl_form', 'id' => $form));
	check(!$r['error'] && 1 === ($r['data']['copied']['tl_form_field'] ?? 0), 'Formular mit Feldern (Tabelle ohne pid)', $r['error'] ? $r['text'] : json_encode($r['data']['copied']));

	$channel = insert('tl_newsletter_channel', array('title' => 'Claude-Test Verteiler', 'jumpTo' => $page));
	insert('tl_newsletter_recipients', array('pid' => $channel, 'email' => 'claude-test@example.org', 'active' => 1));
	$r = $client->call('entity_duplicate', array('table' => 'tl_newsletter_channel', 'id' => $channel));
	check(!$r['error'] && 1 === ($r['data']['skipped']['tl_newsletter_recipients'] ?? 0) && 0 === (int) $pdo->query('SELECT COUNT(*) FROM tl_newsletter_recipients WHERE pid = '.(int) $r['data']['id'])->fetchColumn(), 'Verteiler ohne Abonnenten (gesperrte Tabelle)', $r['error'] ? $r['text'] : $r['data']['hint'] ?? '');

	foreach (array('tl_user' => 1, 'tl_files' => 1) as $table => $id) {
		$r = $client->call('entity_duplicate', array('table' => $table, 'id' => $id));
		check($r['error'], $table.' abgewiesen', $r['text']);
	}

	$log = $pdo->query("SELECT GROUP_CONCAT(DISTINCT CONCAT(tool, ':', result) ORDER BY tool, result) FROM tl_claude_log WHERE tool LIKE 'entity%'")->fetchColumn();
	check(4 === count(explode(',', (string) $log)), 'Protokoll: beide Werkzeuge, ok und abgewiesen', (string) $log);
} finally {
	foreach ($tables as $table) {
		$pdo->exec("DELETE FROM $table WHERE id > ".$before[$table]);
	}

	if ('redakteur' === $mode && is_array($group)) {
		$restore = array_intersect_key($group, array_flip(array('modules', 'pagemounts', 'alexf', 'elements', 'alpty', 'cud')));
		$pdo->prepare('UPDATE tl_user_group SET '.implode(' = ?, ', array_keys($restore)).' = ? WHERE id = ?')->execute(array_merge(array_values($restore), array($group['id'])));
	}

	echo "\n$ok bestanden, $fail fehlgeschlagen\n";
}

exit($fail > 0 ? 1 : 0);
