<?php

declare(strict_types=1);

/*
 * Claude-Bundle: Contao als MCP-Server für Claude — lauffähig unter
 * Contao 5.3 und Contao 5.7.
 *
 * @license LGPL-3.0-or-later
 */

namespace Schachbulle\ContaoClaudeBundle\Tool;

use Schachbulle\ContaoClaudeBundle\Data\CustomElements;
use Schachbulle\ContaoClaudeBundle\Write\RecordWriter;
use Schachbulle\ContaoClaudeBundle\Write\ResultBuilder;

/**
 * entity_duplicate: einen Datensatz samt Kinddatensätzen kopieren.
 */
class EntityDuplicateTool extends AbstractWriteTool
{
	/**
	 * @param RecordWriter   $writer         Kopiert
	 * @param ResultBuilder  $results        Baut die Antwort
	 * @param CustomElements $customElements Schlusselemente von PCT-Umschlägen
	 */
	public function __construct(
		private readonly RecordWriter $writer,
		private readonly ResultBuilder $results,
		private readonly CustomElements $customElements,
	) {
	}

	/**
	 * Liefert den Namen, unter dem Claude das Werkzeug aufruft.
	 *
	 * @return string Der Werkzeugname in snake_case
	 */
	public function getName(): string
	{
		return 'entity_duplicate';
	}

	/**
	 * Liefert den Anzeigenamen für die Oberfläche von Claude.
	 *
	 * @return string Der Titel
	 */
	public function getTitle(): string
	{
		return 'Datensatz kopieren';
	}

	/**
	 * Liefert die Beschreibung, nach der Claude entscheidet, wann es das
	 * Werkzeug nutzt.
	 *
	 * @return string Die Beschreibung
	 */
	public function getDescription(): string
	{
		return 'Kopiert einen Datensatz samt Kinddatensätzen wie „Duplizieren“ im Backend: Inhaltselement (auch PCT CustomElements mit Inhalt), Artikel mit Elementen, Nachricht, Seite mit Artikeln, Formular mit Feldern. Die Kopie ist unveröffentlicht (publish_toggle). values ändert Felder der Kopie im selben Schritt, etwa den Titel. Ohne Ziel landet sie direkt hinter dem Original. Contao übernimmt manche Felder nicht (Alias, Startseiten-Haken, Datum); copied nennt die Anzahl je Tabelle. Archive, Kalender und Seiten mit withSubpages kopieren alle Einträge: vorher mit dryRun zählen.';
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
				'table' => array('type' => 'string', 'description' => 'Tabellenname, etwa „tl_article“.'),
				'id' => array('type' => 'integer', 'minimum' => 1, 'description' => 'ID des Originals.'),
				'values' => array('type' => 'object', 'description' => 'Optional, was in der Kopie anders sein soll. '.self::valuesHint()),
				'afterId' => array('type' => 'integer', 'minimum' => 1, 'description' => 'Kopie direkt hinter diesen Datensatz derselben Tabelle, auch in einem anderen Elterndatensatz.'),
				'beforeId' => array('type' => 'integer', 'minimum' => 1, 'description' => 'Kopie direkt vor diesen Datensatz, sonst wie afterId.'),
				'position' => array('type' => 'string', 'enum' => array('start', 'end', 'before', 'after'), 'description' => 'An den Anfang oder ans Ende des Elterndatensatzes; „before“ und „after“ ergeben sich aus beforeId und afterId. Vorgabe bei parentId: Ende.'),
				'parentId' => array('type' => 'integer', 'minimum' => 0, 'description' => 'Elterndatensatz der Kopie (pid). Weglassen: wie das Original. 0: oberste Ebene eines Baums.'),
				'parentTable' => array('type' => 'string', 'description' => 'Nur bei tl_content zusammen mit parentId, wenn die Elterntabelle wechselt: „tl_article“, „tl_news“ oder „tl_content“ (in ein verschachteltes Element).'),
				'withSubpages' => array('type' => 'boolean', 'description' => 'Nur bei Bäumen wie tl_page: true kopiert auch alle Unterseiten mit ihren Artikeln. Vorgabe false.'),
				'dryRun' => array('type' => 'boolean', 'description' => 'true: nur prüfen und zählen, was kopiert würde; nichts speichern.'),
			),
			'required' => array('table', 'id'),
		);
	}

	/**
	 * Kopiert den Datensatz.
	 *
	 * @param string               $table        Tabelle
	 * @param int                  $id           ID des Originals
	 * @param array<string, mixed> $values       Abweichende Felder der Kopie
	 * @param int|null             $afterId      Datensatz, hinter dem eingefügt wird
	 * @param int|null             $beforeId     Datensatz, vor dem eingefügt wird
	 * @param string|null          $position     start, end, before oder after
	 * @param int|null             $parentId     Elterndatensatz der Kopie
	 * @param string|null          $parentTable  Elterntabelle bei tl_content
	 * @param bool                 $withSubpages Unterseiten mitkopieren
	 * @param bool                 $dryRun       Nur prüfen und zählen
	 *
	 * @return array<string, mixed> Die Kopie und die Anzahl der kopierten Datensätze
	 */
	public function __invoke(string $table, int $id, array $values = array(), ?int $afterId = null, ?int $beforeId = null, ?string $position = null, ?int $parentId = null, ?string $parentTable = null, bool $withSubpages = false, bool $dryRun = false): array
	{
		$partners = array();
		$align = 'tl_content' !== $table || !$this->customElements->isInstalled() ? null : function (int $newId) use (&$partners): void {
			$partners = $this->customElements->alignPartners($newId);
		};

		$copy = $this->writer->duplicate($this->getName(), $table, $id, $values, $parentId, $parentTable, $position, $afterId, $beforeId, $withSubpages, $dryRun, $align);
		$skipped = array_filter($copy['skipped']);
		$extra = array('sourceId' => $id, 'copied' => $copy['copied']);
		$hints = array();

		if (array() !== $skipped) {
			$extra['skipped'] = $skipped;
			$hints[] = 'Kinddatensätze aus für Claude gesperrten Tabellen (skipped) werden nicht kopiert.';
		}

		if ($dryRun) {
			return array('dryRun' => true, 'table' => $table) + $extra + (array() === $hints ? array() : array('hint' => implode(' ', $hints)));
		}

		if ($copy['incomplete']) {
			$hints[] = 'Bei mindestens einem CustomElement fehlt der Inhalt in der Kopie; bitte mit customelement_get prüfen.';
		}

		if (array() !== $partners) {
			$extra['partners'] = $partners;
			$hints[] = 'Die Erweiterung hat die zugehörigen Schlusselemente angelegt; beim Veröffentlichen mit einschalten.';
		}

		if (array() !== $hints) {
			$extra['hint'] = implode(' ', $hints);
		}

		return $this->results->build($table, $copy['id'], 'duplicated', $extra);
	}
}
