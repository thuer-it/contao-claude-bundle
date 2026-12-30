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

/**
 * customelement_get: Felder und Werte von PCT CustomElements lesen.
 */
class CustomelementGetTool extends AbstractReadTool
{
	/**
	 * @param CustomElements $customElements Aufbau und Werte
	 * @param TableAccess    $tableAccess    Prüft tl_content und das Element
	 * @param Connection     $connection     Liest das Element
	 */
	public function __construct(
		private readonly CustomElements $customElements,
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
		return 'customelement_get';
	}

	/**
	 * Liefert den Anzeigenamen für die Oberfläche von Claude.
	 *
	 * @return string Der Titel
	 */
	public function getTitle(): string
	{
		return 'CustomElement lesen';
	}

	/**
	 * Liefert die Beschreibung, nach der Claude entscheidet, wann es das
	 * Werkzeug nutzt.
	 *
	 * @return string Die Beschreibung
	 */
	public function getDescription(): string
	{
		return 'Liest Inhaltselemente der Erweiterung PCT CustomElements (premium-contao-themes.com), deren Felder record_get nicht zeigt. Mit id: die Werte eines Inhaltselements nach Gruppe, Wiederholung (index) und Feldname, dazu mit includeSchema der Aufbau. Mit type: nur der Aufbau eines Elementtyps (Felder, Pflichtangaben, erlaubte Optionen), vor dem Anlegen nötig. Ohne Angaben: alle Elementtypen. Geschrieben wird mit customelement_save.';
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
				'id' => array('type' => 'integer', 'minimum' => 1, 'description' => 'ID des Inhaltselements (tl_content).'),
				'type' => array('type' => 'string', 'description' => 'Elementtyp, etwa „pricelist“; nur ohne id.'),
				'includeSchema' => array('type' => 'boolean', 'description' => 'true: bei id auch den Aufbau und leere Felder liefern. Vor dem Ändern sinnvoll.'),
			),
		);
	}

	/**
	 * Liest Werte, Aufbau oder die Liste der Elementtypen.
	 *
	 * @param int|null    $id            ID des Inhaltselements
	 * @param string|null $type          Elementtyp
	 * @param bool        $includeSchema Aufbau und leere Felder mitliefern
	 *
	 * @return array<string, mixed> types, schema oder id, type, invisible und groups
	 */
	public function __invoke(?int $id = null, ?string $type = null, bool $includeSchema = false): array
	{
		$this->tableAccess->assertReadable('tl_content');

		if (null === $id) {
			return null === $type || '' === $type
				? array('types' => $this->customElements->listTypes())
				: array('schema' => $this->customElements->describe($this->customElements->requireSchema($type)));
		}

		$row = $this->tableAccess->canReadRow('tl_content', $id)
			? $this->connection->fetchAssociative('SELECT * FROM tl_content WHERE id = ?', array($id))
			: false;

		if (false === $row) {
			throw new ToolCallException(sprintf('Das Inhaltselement %d gibt es nicht oder es ist für dich nicht freigegeben.', $id));
		}

		$schema = $this->customElements->requireSchema((string) $row['type']);
		$result = array(
			'id' => $id,
			'type' => $schema['alias'],
			'invisible' => (bool) ($row['invisible'] ?? false),
			'groups' => $this->customElements->readValues($schema, $row[CustomElements::COLUMN] ?? null, !$includeSchema),
		);

		if ($includeSchema) {
			$result['schema'] = $this->customElements->describe($schema);
		}

		return $result;
	}

	/**
	 * Das Werkzeug gibt es nur mit installierter Erweiterung.
	 *
	 * @return bool true, wenn PCT CustomElements geladen ist
	 */
	public function isAvailable(): bool
	{
		return $this->customElements->isInstalled();
	}
}
