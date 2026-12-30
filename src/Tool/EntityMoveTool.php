<?php

declare(strict_types=1);

/*
 * Claude-Bundle: Contao als MCP-Server für Claude — lauffähig unter
 * Contao 5.3 und Contao 5.7.
 *
 * @license LGPL-3.0-or-later
 */

namespace Schachbulle\ContaoClaudeBundle\Tool;

use Schachbulle\ContaoClaudeBundle\Write\RecordWriter;
use Schachbulle\ContaoClaudeBundle\Write\ResultBuilder;

/**
 * entity_move: einen Datensatz umsortieren oder umhängen.
 */
class EntityMoveTool extends AbstractWriteTool
{
	/**
	 * @param RecordWriter  $writer  Verschiebt
	 * @param ResultBuilder $results Baut die Antwort
	 */
	public function __construct(
		private readonly RecordWriter $writer,
		private readonly ResultBuilder $results,
	) {
	}

	/**
	 * Liefert den Namen, unter dem Claude das Werkzeug aufruft.
	 *
	 * @return string Der Werkzeugname in snake_case
	 */
	public function getName(): string
	{
		return 'entity_move';
	}

	/**
	 * Liefert den Anzeigenamen für die Oberfläche von Claude.
	 *
	 * @return string Der Titel
	 */
	public function getTitle(): string
	{
		return 'Datensatz verschieben';
	}

	/**
	 * Liefert die Beschreibung, nach der Claude entscheidet, wann es das
	 * Werkzeug nutzt.
	 *
	 * @return string Die Beschreibung
	 */
	public function getDescription(): string
	{
		return 'Verschiebt einen Datensatz wie „Verschieben“ im Backend: an eine andere Stelle (Inhaltselemente, Artikel, Seiten, Formularfelder) oder in einen anderen Elterndatensatz (Element in einen anderen Artikel, Nachricht in ein anderes Archiv, Seite unter eine andere Seite). Kinddatensätze und Unterseiten ziehen mit. Das Ziel nennt afterId oder beforeId, sonst position und/oder parentId. Contao legt dafür keine Version an; from in der Antwort nennt den alten Platz zum Zurückschieben. Eine verschobene Seite kann eine andere Adresse bekommen. Für Dateien gibt es file_move.';
	}

	/**
	 * Liefert das JSON-Schema der Argumente. Die Schlüssel entsprechen den
	 * Parameternamen von __invoke(); das SDK ordnet die Werte danach zu.
	 *
	 * @return array<string, mixed> Das Schema
	 */
	public function getInputSchema(): array
	{
		return array(
			'type' => 'object',
			'properties' => array(
				'table' => array('type' => 'string', 'description' => 'Tabellenname, etwa „tl_content“.'),
				'id' => array('type' => 'integer', 'minimum' => 1, 'description' => 'ID des Datensatzes, der verschoben wird.'),
				'afterId' => array('type' => 'integer', 'minimum' => 1, 'description' => 'Direkt hinter diesen Datensatz derselben Tabelle, auch wenn er in einem anderen Elterndatensatz liegt.'),
				'beforeId' => array('type' => 'integer', 'minimum' => 1, 'description' => 'Direkt vor diesen Datensatz, sonst wie afterId.'),
				'position' => array('type' => 'string', 'enum' => array('start', 'end', 'before', 'after'), 'description' => 'An den Anfang oder ans Ende des Elterndatensatzes; „before“ und „after“ ergeben sich aus beforeId und afterId. Vorgabe bei parentId: Ende.'),
				'parentId' => array('type' => 'integer', 'minimum' => 0, 'description' => 'Neuer Elterndatensatz (pid), etwa der Artikel oder die übergeordnete Seite. Weglassen: bleibt im bisherigen bzw. in dem von afterId/beforeId. 0: oberste Ebene eines Baums.'),
				'parentTable' => array('type' => 'string', 'description' => 'Nur bei tl_content zusammen mit parentId, wenn die Elterntabelle wechselt: „tl_article“, „tl_news“ oder „tl_content“ (in ein verschachteltes Element).'),
			),
			'required' => array('table', 'id'),
		);
	}

	/**
	 * Verschiebt den Datensatz.
	 *
	 * @param string      $table       Tabelle
	 * @param int         $id          ID des Datensatzes
	 * @param int|null    $afterId     Datensatz, hinter den verschoben wird
	 * @param int|null    $beforeId    Datensatz, vor den verschoben wird
	 * @param string|null $position    start, end, before oder after
	 * @param int|null    $parentId    Neuer Elterndatensatz
	 * @param string|null $parentTable Neue Elterntabelle bei tl_content
	 *
	 * @return array<string, mixed> Der Datensatz danach, alter und neuer Platz
	 */
	public function __invoke(string $table, int $id, ?int $afterId = null, ?int $beforeId = null, ?string $position = null, ?int $parentId = null, ?string $parentTable = null): array
	{
		$move = $this->writer->move($this->getName(), $table, $id, $parentId, $parentTable, $position, $afterId, $beforeId);
		$extra = array('from' => $move['from'], 'to' => $move['to']);

		if ($move['nowPublic']) {
			$extra['hint'] = 'Der Datensatz lag in einem unveröffentlichten Elterndatensatz und ist jetzt öffentlich sichtbar; verstecken geht mit publish_toggle.';
		}

		return $this->results->build($table, $id, 'moved', $extra);
	}
}
