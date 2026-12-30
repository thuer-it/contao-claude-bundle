<?php

declare(strict_types=1);

/*
 * Claude-Bundle: Contao als MCP-Server für Claude.
 *
 * @license LGPL-3.0-or-later
 */

namespace Schachbulle\ContaoClaudeBundle\Tool;

use Doctrine\DBAL\Connection;
use Mcp\Exception\ToolCallException;
use Schachbulle\ContaoClaudeBundle\Data\CustomElements;
use Schachbulle\ContaoClaudeBundle\Data\TableAccess;
use Schachbulle\ContaoClaudeBundle\Write\RecordWriter;
use Schachbulle\ContaoClaudeBundle\Write\ResultBuilder;

/**
 * customelement_save: PCT CustomElements anlegen und ändern.
 */
class CustomelementSaveTool extends AbstractWriteTool
{
	/**
	 * @param CustomElements $customElements Aufbau und Werte
	 * @param RecordWriter   $writer         Speichert mit Rechten, Version und Protokoll
	 * @param ResultBuilder  $results        Baut die Antwort
	 * @param TableAccess    $tableAccess    Prüft tl_content und das Element
	 * @param Connection     $connection     Liest das Element
	 */
	public function __construct(
		private readonly CustomElements $customElements,
		private readonly RecordWriter $writer,
		private readonly ResultBuilder $results,
		private readonly TableAccess $tableAccess,
		private readonly Connection $connection,
	) {
	}

	/**
	 * Liefert den Namen, unter dem Claude das Werkzeug aufruft.
	 *
	 * @return string Der Werkzeugname in snake_case
	 */
	public function getName(): string
	{
		return 'customelement_save';
	}

	/**
	 * Liefert den Anzeigenamen für die Oberfläche von Claude.
	 *
	 * @return string Der Titel
	 */
	public function getTitle(): string
	{
		return 'CustomElement speichern';
	}

	/**
	 * Liefert die Beschreibung, nach der Claude entscheidet, wann es das
	 * Werkzeug nutzt.
	 *
	 * @return string Die Beschreibung
	 */
	public function getDescription(): string
	{
		return 'Legt ein Inhaltselement der Erweiterung PCT CustomElements an oder ändert seine Felder. Ändern: id und groups; nur die genannten Felder ändern sich. Anlegen: type, parentTable, parentId und groups; Neues entsteht unveröffentlicht. Zuerst mit customelement_get Feldnamen, Pflichtangaben und Optionen nachsehen. Eine wiederholbare Gruppe wächst, wenn index genau hinter der letzten vorhandenen liegt; Wiederholungen entfernen oder verschieben geht nur im Backend. Mit dryRun nur prüfen. Es entsteht eine Version (record_history, record_restore).';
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
				'groups' => array(
					'type' => 'array',
					'description' => 'Zu setzende Werte je Gruppe und Wiederholung, wie sie customelement_get liefert.',
					'items' => array(
						'type' => 'object',
						'properties' => array(
							'group' => array('type' => 'string', 'description' => 'Name der Gruppe, etwa „eintrag“.'),
							'index' => array('type' => 'integer', 'minimum' => 0, 'description' => 'Wiederholung ab 0. Ohne Angabe zählen die Einträge derselben Gruppe von 0 hoch.'),
							'fields' => array('type' => 'object', 'description' => 'Feldname → Wert: Dateien als Pfad, Checkboxen als true/false, Auswahl als Optionswert (mehrere als Liste), Überschrift als {unit, value}, Datum als „JJJJ-MM-TT“. Leerer Text leert ein Feld.'),
						),
						'required' => array('group', 'fields'),
					),
				),
				'id' => array('type' => 'integer', 'minimum' => 1, 'description' => 'ID des Inhaltselements; weglassen zum Anlegen.'),
				'type' => array('type' => 'string', 'description' => 'Beim Anlegen: Elementtyp, etwa „pricelist“.'),
				'parentTable' => array('type' => 'string', 'description' => 'Beim Anlegen: Elterntabelle, etwa „tl_article“ (Vorgabe) oder „tl_news“.'),
				'parentId' => array('type' => 'integer', 'minimum' => 1, 'description' => 'Beim Anlegen: ID des Elterndatensatzes.'),
				'position' => array('type' => 'string', 'enum' => array('end', 'start', 'after'), 'description' => 'Beim Anlegen: ans Ende (Vorgabe), an den Anfang oder nach afterId.'),
				'afterId' => array('type' => 'integer', 'minimum' => 1, 'description' => 'Bei position „after“: das Element, hinter dem eingefügt wird.'),
				'dryRun' => array('type' => 'boolean', 'description' => 'true: nur prüfen und die Änderungen zeigen, nichts speichern.'),
			),
			'required' => array('groups'),
		);
	}

	/**
	 * Legt das Element an oder ändert es.
	 *
	 * @param array<mixed> $groups      Angaben mit group, index und fields
	 * @param int|null     $id          ID des Elements beim Ändern
	 * @param string|null  $type        Elementtyp beim Anlegen
	 * @param string       $parentTable Elterntabelle beim Anlegen
	 * @param int|null     $parentId    Elterndatensatz beim Anlegen
	 * @param string       $position    end, start oder after
	 * @param int|null     $afterId     Bezugselement bei after
	 * @param bool         $dryRun      Nur prüfen
	 *
	 * @return array<string, mixed> Änderungen und das gespeicherte Element
	 */
	public function __invoke(array $groups, ?int $id = null, ?string $type = null, string $parentTable = 'tl_article', ?int $parentId = null, string $position = 'end', ?int $afterId = null, bool $dryRun = false): array
	{
		$this->tableAccess->assertReadable('tl_content');

		if (null !== $id) {
			return $this->update($id, $groups, $type, $dryRun);
		}

		if (null === $type || '' === $type || null === $parentId) {
			throw new ToolCallException('Zum Ändern fehlt die id, zum Anlegen fehlen type und parentId.');
		}

		$schema = $this->customElements->requireSchema($type);
		$plan = $this->customElements->plan($schema, null, $groups);

		if ($dryRun) {
			return array('dryRun' => true, 'action' => 'create', 'type' => $type, 'groups' => $this->customElements->readValues($schema, $plan['column']));
		}

		$partners = array();
		$id = $this->writer->create(
			$this->getName(),
			'tl_content',
			array('type' => $type),
			$parentId,
			$parentTable,
			$position,
			$afterId,
			array(CustomElements::COLUMN => $plan['column']),
			'start' !== $schema['wrapper'] ? null : function (int $newId) use (&$partners): void {
				$partners = $this->alignPartners($newId);
			},
		);

		$extra = array() === $partners ? array() : array('partners' => $partners, 'hint' => 'Die Erweiterung hat die zugehörigen Schlusselemente angelegt; beim Veröffentlichen mit einschalten.');

		return $this->result($id, 'created', $schema, $extra);
	}

	/**
	 * Ändert ein vorhandenes Element.
	 *
	 * @param int          $id     ID des Elements
	 * @param array<mixed> $groups Angaben mit group, index und fields
	 * @param string|null  $type   Angegebener Typ, muss zum Element passen
	 * @param bool         $dryRun Nur prüfen
	 *
	 * @return array<string, mixed> Änderungen und das Element
	 */
	private function update(int $id, array $groups, ?string $type, bool $dryRun): array
	{
		$row = $this->tableAccess->canReadRow('tl_content', $id)
			? $this->connection->fetchAssociative('SELECT * FROM tl_content WHERE id = ?', array($id))
			: false;

		if (false === $row) {
			throw new ToolCallException(sprintf('Das Inhaltselement %d gibt es nicht oder es ist für dich nicht freigegeben.', $id));
		}

		if (null !== $type && '' !== $type && $type !== $row['type']) {
			throw new ToolCallException(sprintf('Das Inhaltselement %d hat den Typ „%s“; ein Wechsel ist hier nicht möglich.', $id, $row['type']));
		}

		$schema = $this->customElements->requireSchema((string) $row['type']);
		$plan = $this->customElements->plan($schema, $row[CustomElements::COLUMN] ?? null, $groups);

		if ($dryRun) {
			return array('dryRun' => true, 'action' => 'update', 'id' => $id, 'type' => $schema['alias'], 'changes' => $plan['changes']);
		}

		if (array() === $plan['changes']) {
			return $this->result($id, 'unchanged', $schema, array('changes' => array()));
		}

		$this->writer->update($this->getName(), 'tl_content', $id, array(), array(CustomElements::COLUMN => $plan['column']));

		return $this->result($id, 'updated', $schema, array('changes' => $plan['changes']));
	}

	/**
	 * Versteckt die Schlusselemente, die PCT zu einem Umschlag selbst anlegt.
	 *
	 * Sie entstehen sichtbar direkt hinter dem Anfangselement. Bleibt dieses
	 * versteckt, gäbe die Seite sonst ein Ende ohne Anfang aus.
	 *
	 * @param int $id ID des Anfangselements
	 *
	 * @return list<array{id: int, type: string}> Die Schlusselemente
	 */
	private function alignPartners(int $id): array
	{
		$row = $this->connection->fetchAssociative('SELECT pid, ptable, invisible FROM tl_content WHERE id = ?', array($id)) ?: array();
		$partners = array();

		foreach ($this->connection->fetchAllAssociative('SELECT id, type FROM tl_content WHERE id > ? AND pid = ? AND ptable = ? ORDER BY sorting', array($id, $row['pid'] ?? 0, $row['ptable'] ?? '')) as $partner) {
			$schema = $this->customElements->getSchema((string) $partner['type']);

			if (null === $schema || !\in_array($schema['wrapper'], array('stop', 'divider'), true)) {
				continue;
			}

			$this->connection->executeStatement('UPDATE tl_content SET invisible = ? WHERE id = ?', array($row['invisible'], $partner['id']));
			$partners[] = array('id' => (int) $partner['id'], 'type' => (string) $partner['type']);
		}

		return $partners;
	}

	/**
	 * Baut die Antwort mit den gespeicherten Werten.
	 *
	 * @param int                  $id     ID des Elements
	 * @param string               $action created, updated oder unchanged
	 * @param array<string, mixed> $schema Aufbau des Elementtyps
	 * @param array<string, mixed> $extra  Weitere Angaben
	 *
	 * @return array<string, mixed> Wie bei content_update, dazu groups
	 */
	private function result(int $id, string $action, array $schema, array $extra): array
	{
		$column = $this->connection->fetchOne('SELECT '.CustomElements::COLUMN.' FROM tl_content WHERE id = ?', array($id));

		return $this->results->build('tl_content', $id, $action, $extra + array('groups' => $this->customElements->readValues($schema, $column)));
	}

	/**
	 * Das Werkzeug gibt es nur bei freigegebenem Schreiben und mit installierter Erweiterung.
	 *
	 * @return bool true, wenn beides zutrifft
	 */
	public function isAvailable(): bool
	{
		return parent::isAvailable() && $this->customElements->isInstalled();
	}
}
