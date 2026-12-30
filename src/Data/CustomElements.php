<?php

declare(strict_types=1);

/*
 * Claude-Bundle: Contao als MCP-Server für Claude.
 *
 * @license LGPL-3.0-or-later
 */

namespace Schachbulle\ContaoClaudeBundle\Data;

use Contao\StringUtil;
use Contao\Validator;
use Doctrine\DBAL\Connection;
use Mcp\Exception\ToolCallException;
use Schachbulle\ContaoClaudeBundle\Security\Permissions;
use Schachbulle\ContaoClaudeBundle\Write\ValueConverter;

/**
 * Liest und füllt Inhaltselemente der Erweiterung PCT CustomElements.
 *
 * Die Erweiterung (premium-contao-themes.com) ist nicht Teil des Bundles und
 * wird nicht vorausgesetzt; ohne sie bieten sich die Werkzeuge nicht an.
 * Gelesen werden nur ihre Tabellen, ihr Code wird nicht aufgerufen: Die
 * Backend-Maske speichert Rohwerte ohne Prüfung und braucht für jede
 * Wiederholung einer Gruppe einen eigenen Seitenaufruf.
 */
class CustomElements
{
	/**
	 * Spalte in tl_content mit allen Werten.
	 */
	public const COLUMN = 'pct_customelement';

	/**
	 * @var array<string, array<string, mixed>|null> Zwischenspeicher je Elementtyp
	 */
	private array $schemas = array();

	/**
	 * @param Connection          $connection    Liest die Tabellen der Erweiterung
	 * @param Permissions         $permissions   Gruppen des Benutzers
	 * @param RecordFormatter     $formatter     Macht Dateien und Texte lesbar
	 * @param ValueConverter      $converter     Wandelt Dateipfade in UUIDs
	 */
	public function __construct(
		private readonly Connection $connection,
		private readonly Permissions $permissions,
		private readonly RecordFormatter $formatter,
		private readonly ValueConverter $converter,
	) {
	}

	/**
	 * Gibt an, ob die Erweiterung installiert ist.
	 *
	 * Erkannt am Eingabefeld, das sie in ihrer config.php anmeldet. Das
	 * hängt nicht davon ab, unter welchem Bundle-Namen sie geladen ist.
	 *
	 * @return bool true, wenn PCT CustomElements geladen ist
	 */
	public function isInstalled(): bool
	{
		return isset($GLOBALS['BE_FFL']['pct_customelement']);
	}

	/**
	 * Listet die Elementtypen, die der Benutzer verwenden darf.
	 *
	 * @return list<array<string, mixed>> type, title und bei Umschlägen wrapper
	 */
	public function listTypes(): array
	{
		$types = array();

		foreach ($this->connection->fetchAllAssociative("SELECT * FROM tl_pct_customelement WHERE alias != '' AND tstamp > 0 ORDER BY title") as $row) {
			if (empty($row['isCTE']) || $this->isLocked($row)) {
				continue;
			}

			$type = array('type' => (string) $row['alias'], 'title' => self::text($row['title']));

			if ('' !== (string) ($row['isWrapper'] ?? '')) {
				$type['wrapper'] = (string) $row['isWrapper'];
			}

			$types[] = $type;
		}

		return $types;
	}

	/**
	 * Liefert den Aufbau eines Elementtyps.
	 *
	 * Gruppen und Felder, die nur bestimmten Benutzergruppen offenstehen, sind
	 * mit locked gekennzeichnet; beim Schreiben müssen sie erhalten bleiben.
	 *
	 * @param string $type Alias des Elementtyps
	 *
	 * @return array<string, mixed>|null Der Aufbau, null bei anderen Elementtypen
	 */
	public function getSchema(string $type): ?array
	{
		if (!$this->isInstalled() || '' === $type) {
			return null;
		}

		if (\array_key_exists($type, $this->schemas)) {
			return $this->schemas[$type];
		}

		$element = $this->connection->fetchAssociative('SELECT * FROM tl_pct_customelement WHERE alias = ? AND tstamp > 0', array($type));

		if (false === $element || empty($element['isCTE'])) {
			return $this->schemas[$type] = null;
		}

		$groups = array();

		foreach ($this->connection->fetchAllAssociative('SELECT * FROM tl_pct_customelement_group WHERE pid = ? AND tstamp > 0 ORDER BY sorting', array($element['id'])) as $row) {
			if (empty($row['published'])) {
				continue;
			}

			$groups[] = array(
				'id' => (int) $row['id'],
				'alias' => (string) $row['alias'],
				'name' => (string) $row['alias'] ?: 'gruppe_'.$row['id'],
				'title' => self::text($row['title']),
				'repeatable' => !empty($row['allowCopy']),
				'locked' => $this->isLocked($row),
				'attributes' => $this->loadAttributes((int) $row['id']),
			);
		}

		return $this->schemas[$type] = array(
			'id' => (int) $element['id'],
			'alias' => (string) $element['alias'],
			'title' => self::text($element['title']),
			'tstamp' => (int) $element['tstamp'],
			'wrapper' => (string) ($element['isWrapper'] ?? ''),
			'locked' => $this->isLocked($element),
			'groups' => $groups,
		);
	}

	/**
	 * Liefert den Aufbau oder sagt, was stattdessen zu tun ist.
	 *
	 * @param string $type Alias des Elementtyps
	 *
	 * @return array<string, mixed> Der Aufbau
	 *
	 * @throws ToolCallException Bei unbekanntem oder gesperrtem Elementtyp
	 */
	public function requireSchema(string $type): array
	{
		$schema = $this->getSchema($type);

		if (null === $schema || $schema['locked']) {
			throw new ToolCallException(sprintf('„%s“ ist kein CustomElement oder für dich nicht freigegeben. customelement_get ohne Angaben listet die vorhandenen; andere Elemente bearbeitest du mit content_update.', $type));
		}

		return $schema;
	}

	/**
	 * Beschreibt den Aufbau für Claude.
	 *
	 * @param array<string, mixed> $schema Aufbau aus getSchema()
	 *
	 * @return array<string, mixed> type, title und die zugänglichen Gruppen mit Feldern
	 */
	public function describe(array $schema): array
	{
		$groups = array();

		foreach ($schema['groups'] as $group) {
			if ($group['locked']) {
				continue;
			}

			$fields = array();

			foreach ($group['attributes'] as $attribute) {
				if ($attribute['locked'] || !CustomElementMapper::hasValue($attribute)) {
					continue;
				}

				$field = array('title' => $attribute['title'], 'type' => $attribute['type']);

				foreach (array('description', 'default', 'rgxp', 'min', 'max', 'extensions') as $key) {
					if ('' !== (string) $attribute[$key]) {
						$field[$key] = $attribute[$key];
					}
				}

				foreach (array('mandatory', 'multiple') as $key) {
					if ($attribute[$key]) {
						$field[$key] = true;
					}
				}

				if (\in_array($attribute['type'], array('select', 'checkboxMenu'), true)) {
					$field['options'] = array();

					foreach ((array) $attribute['options'] as $option) {
						if (\is_array($option)) {
							$field['options'][(string) ($option['value'] ?? '')] = self::text($option['label'] ?? '');
						}
					}
				} elseif ('headline' === $attribute['type']) {
					$field['units'] = CustomElementMapper::optionValues($attribute);
				}

				$children = CustomElementMapper::children($attribute);

				if (array() !== $children) {
					$field['extraFields'] = array_map(static fn (string $child): string => $attribute['name'].'_'.$child, $children);
				}

				$fields[$attribute['name']] = $field;
			}

			$groups[] = array('group' => $group['name'], 'title' => $group['title'], 'repeatable' => $group['repeatable'], 'fields' => $fields);
		}

		$result = array('type' => $schema['alias'], 'title' => $schema['title']);

		if ('' !== $schema['wrapper']) {
			$result['wrapper'] = $schema['wrapper'];
		}

		return $result + array('groups' => $groups);
	}

	/**
	 * Liest die Werte eines Inhaltselements unter ihren Feldnamen.
	 *
	 * @param array<string, mixed> $schema    Aufbau des Elementtyps
	 * @param mixed                $column    Inhalt der Spalte
	 * @param bool                 $skipEmpty Leere Felder weglassen
	 *
	 * @return list<array{group: string, index: int, fields: array<string, mixed>}> Gruppen in Reihenfolge der Ausgabe
	 */
	public function readValues(array $schema, $column, bool $skipEmpty = true): array
	{
		$groups = array();

		foreach (CustomElementMapper::read($schema, self::decode($column)) as $entry) {
			$fields = array();

			foreach ($entry['values'] as $field) {
				$value = $this->toReadable($field['attribute'], $field['child'], $field['value']);

				if (!$skipEmpty || !\in_array($value, array(null, '', false, array()), true)) {
					$fields[$field['name']] = $value;
				}
			}

			$groups[] = array('group' => $entry['group']['name'], 'index' => $entry['index'], 'fields' => $fields);
		}

		return $groups;
	}

	/**
	 * Bildet einen kurzen Textauszug aus den Textfeldern.
	 *
	 * @param array<string, mixed> $schema Aufbau des Elementtyps
	 * @param mixed                $column Inhalt der Spalte
	 *
	 * @return string Der Auszug, leer ohne Text
	 */
	public function excerpt(array $schema, $column): string
	{
		$parts = array();

		foreach (CustomElementMapper::read($schema, self::decode($column)) as $entry) {
			foreach ($entry['values'] as $field) {
				if (null !== $field['child'] || !\in_array($field['attribute']['type'], array('text', 'textarea', 'headline'), true)) {
					continue;
				}

				$value = \is_array($field['value']) ? ($field['value']['value'] ?? '') : $field['value'];

				if (\is_scalar($value) && '' !== trim((string) $value)) {
					$parts[] = (string) $value;
				}
			}
		}

		return RecordFormatter::excerpt(implode(' · ', $parts));
	}

	/**
	 * Berechnet den neuen Inhalt der Spalte.
	 *
	 * @param array<string, mixed> $schema Aufbau des Elementtyps
	 * @param mixed                $column Bisheriger Inhalt, null bei einem neuen Element
	 * @param array<mixed>         $groups Angaben mit group, index und fields
	 *
	 * @return array{column: string, changes: list<array<string, mixed>>} Neuer Inhalt und Änderungen
	 *
	 * @throws ToolCallException Mit allen abgelehnten Werten
	 */
	public function plan(array $schema, $column, array $groups): array
	{
		$result = CustomElementMapper::write(
			$schema,
			self::decode($column),
			$groups,
			fn (array $attribute, ?string $child, $value) => $this->toStored($attribute, $child, $value),
			static fn (): string => self::newKey(),
		);

		if (array() !== $result['errors']) {
			throw new ToolCallException("Nicht gespeichert, diese Angaben passen nicht:\n- ".implode("\n- ", $result['errors']));
		}

		$changes = array();

		foreach ($result['changes'] as $change) {
			$changes[] = array(
				'group' => $change['group'],
				'index' => $change['index'],
				'field' => $change['field'],
				'old' => $this->toReadable($change['attribute'], $change['child'], $change['old']),
				'new' => $this->toReadable($change['attribute'], $change['child'], $change['new']),
			);
		}

		$data = $result['data'];

		if (\defined('PCT_CUSTOMELEMENTS_VERSION')) {
			$data['version'] = \constant('PCT_CUSTOMELEMENTS_VERSION');
		}

		return array('column' => serialize($data), 'changes' => $changes);
	}

	/**
	 * Lädt die veröffentlichten Felder einer Gruppe.
	 *
	 * @param int $groupId ID der Gruppe
	 *
	 * @return list<array<string, mixed>> Die Felder
	 */
	private function loadAttributes(int $groupId): array
	{
		$attributes = array();

		foreach ($this->connection->fetchAllAssociative('SELECT * FROM tl_pct_customelement_attribute WHERE pid = ? AND tstamp > 0 ORDER BY sorting', array($groupId)) as $row) {
			if (empty($row['published']) || '' === (string) $row['uuid']) {
				continue;
			}

			$type = (string) $row['type'];
			$attributes[] = array(
				'id' => (int) $row['id'],
				'uuid' => (string) $row['uuid'],
				'alias' => (string) $row['alias'],
				'name' => (string) $row['alias'] ?: 'feld_'.$row['id'],
				'title' => self::text($row['title']),
				'description' => self::text($row['description'] ?? ''),
				'type' => $type,
				'options' => StringUtil::deserialize($row['options'] ?? null, true),
				'default' => \in_array($type, array('text', 'textarea', 'checkbox'), true) ? (string) ($row['defaultValue'] ?? '') : '',
				'mandatory' => !empty($row['eval_mandatory']),
				'multiple' => 'gallery' === $type || 'checkboxMenu' === $type || (\in_array($type, array('files', 'select'), true) && !empty($row['eval_multiple'])),
				'blank' => !empty($row['eval_includeBlankOption']),
				'radio' => !empty($row['isRadio']),
				'rgxp' => 'timestamp' === $type ? (string) ($row['date_rgxp'] ?? '') : (string) ($row['eval_rgxp'] ?? ''),
				'min' => 'number' === $type ? (string) ($row['min_value'] ?? '') : '',
				'max' => 'number' === $type ? (string) ($row['max_value'] ?? '') : '',
				'extensions' => \in_array($type, array('files', 'image', 'gallery'), true) ? (string) ($row['eval_extensions'] ?? '') : '',
				'locked' => $this->isLocked($row),
			);
		}

		return $attributes;
	}

	/**
	 * Prüft die Einschränkung auf Benutzergruppen („Element schützen“).
	 *
	 * @param array<string, mixed> $row Element, Gruppe oder Feld
	 *
	 * @return bool true, wenn der Benutzer keinen Zugriff hat
	 */
	private function isLocked(array $row): bool
	{
		if (empty($row['protected']) || $this->permissions->isAdmin()) {
			return false;
		}

		$allowed = array_map('intval', StringUtil::deserialize($row['user_groups'] ?? null, true));
		$groups = array_map('intval', StringUtil::deserialize($this->permissions->getUser()->groups, true));

		return array() === array_intersect($allowed, $groups);
	}

	/**
	 * Macht einen gespeicherten Wert lesbar.
	 *
	 * @param array<string, mixed> $attribute Feld aus dem Schema
	 * @param string|null          $child     Zusatzangabe
	 * @param mixed                $value     Gespeicherter Wert
	 *
	 * @return mixed Wert in der Form, die toStored() annimmt
	 */
	private function toReadable(array $attribute, ?string $child, $value)
	{
		if (null !== $child) {
			if (\in_array($child, array('fullsize', 'target', 'lightbox'), true)) {
				return (bool) $value;
			}

			return \is_array($value) && '' === implode('', array_map(static fn ($part): string => \is_scalar($part) ? (string) $part : '', $value)) ? '' : self::restore($value);
		}

		switch ($attribute['type']) {
			case 'checkbox':
				return (bool) $value;

			case 'image':
			case 'files':
			case 'gallery':
				$files = array();

				foreach (\is_array($value) ? $value : self::splitFiles((string) $value) as $file) {
					if (\is_string($file) && '' !== $file) {
						$files[] = Validator::isUuid($file) ? $this->formatter->describeFile($file) : $file;
					}
				}

				return $attribute['multiple'] ? $files : ($files[0] ?? '');

			case 'timestamp':
				return \in_array($attribute['rgxp'], array('date', 'datim', 'time'), true) ? (RecordFormatter::formatDate($value, $attribute['rgxp']) ?? '') : $value;

			case 'headline':
				return \is_array($value) && '' === (string) ($value['value'] ?? '') ? '' : self::restore($value);

			case 'colorpicker':
				return \is_array($value) && '' === implode('', $value) ? '' : $value;
		}

		return self::restore($value);
	}

	/**
	 * Prüft einen Wert und wandelt ihn in die Schreibweise der Erweiterung.
	 *
	 * @param array<string, mixed> $attribute Feld aus dem Schema
	 * @param string|null          $child     Zusatzangabe
	 * @param mixed                $value     Wert von Claude
	 *
	 * @return mixed Der zu speichernde Wert
	 *
	 * @throws \InvalidArgumentException Mit dem Grund der Ablehnung
	 */
	private function toStored(array $attribute, ?string $child, $value)
	{
		if (null !== $child) {
			if ('size' === $child) {
				return \is_array($value) ? array_pad(array_map('strval', array_values(self::flat($value))), 3, '') : array('', '', (string) self::scalar($value));
			}

			return \in_array($child, array('fullsize', 'target', 'lightbox'), true) ? self::checkbox($value) : self::scalar($value);
		}

		switch ($attribute['type']) {
			case 'checkbox':
				return self::checkbox($value);

			case 'select':
			case 'checkboxMenu':
				$allowed = CustomElementMapper::optionValues($attribute);
				$list = array_values(array_filter(array_map('strval', self::flat(\is_array($value) ? $value : array(self::scalar($value)))), static fn (string $entry): bool => '' !== $entry));
				$unknown = array_diff($list, $allowed);

				if (array() !== $unknown) {
					throw new \InvalidArgumentException(sprintf('„%s“ ist keine Option; erlaubt sind %s.', implode('“, „', $unknown), implode(', ', $allowed)));
				}

				if ($attribute['multiple']) {
					return array() === $list ? '' : $list;
				}

				if (\count($list) > 1) {
					throw new \InvalidArgumentException('Nur ein Wert erlaubt.');
				}

				return $list[0] ?? '';

			case 'image':
			case 'files':
			case 'gallery':
				return $this->storeFiles($attribute, $value);

			case 'headline':
				$units = CustomElementMapper::optionValues($attribute) ?: array('h1', 'h2', 'h3', 'h4', 'h5', 'h6');
				$headline = \is_array($value) ? $value : array('value' => $value);
				$unit = self::scalar($headline['unit'] ?? $units[0]);

				if (!\in_array($unit, $units, true)) {
					throw new \InvalidArgumentException(sprintf('„%s“ ist als Ebene nicht erlaubt; möglich sind %s.', $unit, implode(', ', $units)));
				}

				return array('unit' => $unit, 'value' => self::scalar($headline['value'] ?? ''));

			case 'timestamp':
				return self::timestamp(self::scalar($value), $attribute['rgxp']);

			case 'colorpicker':
				$color = \is_array($value) ? array_values(self::flat($value)) : array($value);

				return array(ltrim(self::scalar($color[0] ?? ''), '#'), self::scalar($color[1] ?? ''));

			case 'table':
			case 'list':
			case 'optionWizard':
				if (!\is_array($value)) {
					throw new \InvalidArgumentException('Erwartet eine Liste.');
				}

				return $value;

			case 'number':
				$number = self::scalar($value);

				if ('' !== $number && !is_numeric($number)) {
					throw new \InvalidArgumentException('Erwartet eine Zahl.');
				}

				if ('' !== $number && (('' !== $attribute['min'] && (float) $attribute['min'] < (float) $attribute['max'] && $number < (float) $attribute['min']) || ((float) $attribute['max'] > 0 && $number > (float) $attribute['max']))) {
					throw new \InvalidArgumentException(sprintf('Liegt nicht zwischen %s und %s.', $attribute['min'], $attribute['max']));
				}

				return $number;

			case 'text':
			case 'textarea':
			case 'url':
			case 'include':
				$text = self::scalar($value);

				if ('' !== $text && (('digit' === $attribute['rgxp'] && !is_numeric($text)) || ('natural' === $attribute['rgxp'] && !ctype_digit($text)))) {
					throw new \InvalidArgumentException('Erwartet eine Zahl.');
				}

				if ('' !== $text && 'email' === $attribute['rgxp'] && !str_contains($text, '{{') && !Validator::isEmail($text)) {
					throw new \InvalidArgumentException('Erwartet eine E-Mail-Adresse.');
				}

				return $text;
		}

		// Feldtypen anderer Erweiterungen, etwa die Symbolauswahl
		return \is_array($value) ? $value : self::scalar($value);
	}

	/**
	 * Wandelt Dateipfade in die Schreibweise der Erweiterung.
	 *
	 * @param array<string, mixed> $attribute Feld aus dem Schema
	 * @param mixed                $value     Pfad, UUID, Angabe aus customelement_get oder Liste davon
	 *
	 * @return string UUIDs, bei mehreren mit Komma getrennt
	 *
	 * @throws \InvalidArgumentException Bei unbekannter oder unzulässiger Datei
	 */
	private function storeFiles(array $attribute, $value): string
	{
		if (\is_array($value) && (isset($value['uuid']) || isset($value['path']))) {
			$value = array($value);
		}

		try {
			$uuids = $this->converter->toPost($attribute['name'], array('inputType' => 'fileTree'), $value);
		} catch (ToolCallException $exception) {
			throw new \InvalidArgumentException($exception->getMessage(), 0, $exception);
		}

		$files = self::splitFiles((string) $uuids);

		if (!$attribute['multiple'] && \count($files) > 1) {
			throw new \InvalidArgumentException('Nur eine Datei erlaubt.');
		}

		$allowed = array_filter(array_map('trim', explode(',', strtolower($attribute['extensions']))));

		foreach ($files as $file) {
			$path = (string) $this->formatter->describeFile($file)['path'];
			$extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

			if (array() !== $allowed && '' !== $extension && !\in_array($extension, $allowed, true)) {
				throw new \InvalidArgumentException(sprintf('%s hat nicht den erlaubten Dateityp (%s).', $path, implode(', ', $allowed)));
			}
		}

		return implode(',', $files);
	}

	/**
	 * Liest die Spalte.
	 *
	 * @param mixed $column Serialisierter Inhalt
	 *
	 * @return array<string, mixed> Der Inhalt, leer bei einem neuen Element
	 */
	private static function decode($column): array
	{
		$data = \is_string($column) && '' !== $column ? @unserialize($column, array('allowed_classes' => false)) : $column;

		return \is_array($data) ? $data : array();
	}

	/**
	 * Erzeugt einen Schlüssel für ein Feld einer Wiederholung.
	 *
	 * Ohne Unterstrich, weil dahinter die Zusatzangabe steht, und mit einem
	 * Buchstaben am Anfang, damit PHP ihn nicht zur Zahl macht.
	 *
	 * @return string 16 Zeichen
	 */
	private static function newKey(): string
	{
		return 'c'.substr(bin2hex(random_bytes(8)), 1);
	}

	/**
	 * @param string $value UUIDs mit Komma
	 *
	 * @return list<string> Die UUIDs
	 */
	private static function splitFiles(string $value): array
	{
		// Binäre UUIDs aus alten Datenbeständen können jedes Byte enthalten
		return Validator::isBinaryUuid($value) ? array($value) : array_values(array_filter(array_map('trim', explode(',', $value))));
	}

	/**
	 * @param mixed $value Wert einer Checkbox
	 *
	 * @return string „1“ oder leer
	 */
	private static function checkbox($value): string
	{
		return \in_array(\is_string($value) ? strtolower(trim($value)) : $value, array(true, 1, '1', 'true', 'ja', 'yes', 'on'), true) ? '1' : '';
	}

	/**
	 * @param mixed $value Einzelwert
	 *
	 * @return string Der Wert als Text
	 *
	 * @throws \InvalidArgumentException Bei einer Liste
	 */
	private static function scalar($value): string
	{
		if (\is_array($value)) {
			throw new \InvalidArgumentException('Erwartet einen einzelnen Wert, keine Liste.');
		}

		return \is_bool($value) ? ($value ? '1' : '') : (string) $value;
	}

	/**
	 * @param array<mixed> $value Liste
	 *
	 * @return array<mixed> Dieselbe Liste
	 *
	 * @throws \InvalidArgumentException Bei verschachtelten Einträgen
	 */
	private static function flat(array $value): array
	{
		foreach ($value as $entry) {
			self::scalar($entry);
		}

		return $value;
	}

	/**
	 * Wandelt eine Zeitangabe in den Zeitstempel, den die Erweiterung ablegt.
	 *
	 * @param string $value „JJJJ-MM-TT“, mit Uhrzeit, „HH:MM“ oder Zeitstempel
	 * @param string $rgxp  date, datim oder time
	 *
	 * @return int|string Zeitstempel oder leer
	 *
	 * @throws \InvalidArgumentException Bei einer anderen Schreibweise
	 */
	private static function timestamp(string $value, string $rgxp)
	{
		if ('' === $value) {
			return '';
		}

		if (preg_match('/^\d{9,11}$/', $value)) {
			return (int) $value;
		}

		$pattern = 'time' === $rgxp ? '/^\d{2}:\d{2}$/' : '/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?([+-]\d{2}:\d{2})?)?$/';
		$parsed = preg_match($pattern, $value) ? strtotime('time' === $rgxp ? '1970-01-01 '.$value : $value) : false;

		if (false === $parsed) {
			throw new \InvalidArgumentException(sprintf('„%s“ ist keine gültige Zeitangabe (JJJJ-MM-TT, JJJJ-MM-TT HH:MM oder HH:MM).', $value));
		}

		return $parsed;
	}

	/**
	 * Wandelt Contaos Ersatzschreibweisen in Texten zurück.
	 *
	 * @param mixed $value Text oder Liste
	 *
	 * @return mixed Derselbe Wert, lesbar
	 */
	private static function restore($value)
	{
		if (\is_array($value)) {
			return array_map(static fn ($entry) => self::restore($entry), $value);
		}

		return \is_string($value) ? StringUtil::restoreBasicEntities($value) : $value;
	}

	/**
	 * @param mixed $value Beschriftung aus der Datenbank
	 *
	 * @return string Schlichter Text
	 */
	private static function text($value): string
	{
		return trim(html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	}

	/**
	 * Versteckt die Schlusselemente, die PCT zu einem Umschlag selbst anlegt.
	 *
	 * Sie entstehen sichtbar direkt hinter dem Anfangselement. Bleibt dieses
	 * versteckt, gäbe die Seite sonst ein Ende ohne Anfang aus.
	 *
	 * Bei anderen Elementtypen geschieht nichts.
	 *
	 * @param int $id ID des Anfangselements
	 *
	 * @return list<array{id: int, type: string}> Die Schlusselemente
	 */
	public function alignPartners(int $id): array
	{
		$row = $this->connection->fetchAssociative('SELECT type, pid, ptable, invisible FROM tl_content WHERE id = ?', array($id)) ?: array();
		$partners = array();

		if ('start' !== ($this->getSchema((string) ($row['type'] ?? ''))['wrapper'] ?? null)) {
			return $partners;
		}

		foreach ($this->connection->fetchAllAssociative('SELECT id, type FROM tl_content WHERE id > ? AND pid = ? AND ptable = ? ORDER BY sorting', array($id, $row['pid'] ?? 0, $row['ptable'] ?? '')) as $partner) {
			$schema = $this->getSchema((string) $partner['type']);

			if (null === $schema || !\in_array($schema['wrapper'], array('stop', 'divider'), true)) {
				continue;
			}

			$this->connection->executeStatement('UPDATE tl_content SET invisible = ? WHERE id = ?', array($row['invisible'], $partner['id']));
			$partners[] = array('id' => (int) $partner['id'], 'type' => (string) $partner['type']);
		}

		return $partners;
	}
}
