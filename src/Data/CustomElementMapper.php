<?php

declare(strict_types=1);

/*
 * Claude-Bundle: Contao als MCP-Server für Claude.
 *
 * @license LGPL-3.0-or-later
 */

namespace Schachbulle\ContaoClaudeBundle\Data;

/**
 * Übersetzt zwischen Feldnamen und der Ablage von PCT CustomElements.
 *
 * Die Erweiterung speichert alle Werte eines Elements in einer Spalte
 * (tl_content.pct_customelement) unter zufälligen Schlüsseln („uuid“):
 *
 * - values: Schlüssel → Wert, Zusatzangaben als „Schlüssel_option“
 * - groups: Reihenfolge der Gruppen mit den Schlüsseln ihrer Felder; eine
 *   wiederholte Gruppe trägt isCopy und numCopy
 * - clones: Feld-ID → numCopy → Schlüssel der Wiederholungen
 * - uuids, tstamp, alias, customelement, version
 *
 * Gelesen und geschrieben wird entlang von groups. In values stehen bei
 * älteren Elementen auch Werte gelöschter Felder; sie bleiben unangetastet.
 * Diese Klasse kennt weder Datenbank noch Contao.
 */
final class CustomElementMapper
{
	/**
	 * Feldtypen, deren Zusatzangaben eigene Werte haben.
	 */
	private const CHILD_TYPES = array('image', 'files', 'gallery', 'url');

	/**
	 * Optionen, die nur das Eingabefeld steuern und keinen Wert speichern.
	 */
	private const CONTROL_OPTIONS = array('pagepicker', 'datepicker');

	/**
	 * Feldtypen ohne eigenen Wert.
	 */
	private const VALUELESS_TYPES = array('backend_explanation');

	/**
	 * Liefert die Zusatzangaben eines Feldes, etwa „alt“ und „size“ beim Bild.
	 *
	 * @param array<string, mixed> $attribute Feld aus dem Schema
	 *
	 * @return list<string> Namen der Zusatzangaben
	 */
	public static function children(array $attribute): array
	{
		if (!\in_array($attribute['type'], self::CHILD_TYPES, true) || ('files' === $attribute['type'] && $attribute['multiple'])) {
			return array();
		}

		return array_values(array_filter(
			(array) $attribute['options'],
			static fn ($option): bool => \is_string($option) && '' !== $option && !\in_array($option, self::CONTROL_OPTIONS, true),
		));
	}

	/**
	 * Gibt an, ob ein Feld einen Wert speichert.
	 *
	 * @param array<string, mixed> $attribute Feld aus dem Schema
	 *
	 * @return bool false bei reinen Hinweistexten im Backend
	 */
	public static function hasValue(array $attribute): bool
	{
		return !\in_array($attribute['type'], self::VALUELESS_TYPES, true);
	}

	/**
	 * Liest die Werte eines Elements in der Reihenfolge der Ausgabe.
	 *
	 * @param array<string, mixed> $schema Aufbau des Elements (CustomElements::getSchema())
	 * @param array<string, mixed> $data   Inhalt der Spalte
	 *
	 * @return list<array{group: array<string, mixed>, index: int, values: list<array{name: string, attribute: array<string, mixed>, child: string|null, value: mixed}>}>
	 */
	public static function read(array $schema, array $data): array
	{
		$values = (array) ($data['values'] ?? array());
		$result = array();
		$count = array();

		foreach (self::entries($schema, $data) as $entry) {
			if (null === $entry['group']) {
				continue;
			}

			$group = $entry['group'];
			$index = $count[$group['name']] ?? 0;
			$count[$group['name']] = $index + 1;

			if ($group['locked']) {
				continue;
			}

			$fields = array();

			foreach ($group['attributes'] as $attribute) {
				if ($attribute['locked'] || !self::hasValue($attribute)) {
					continue;
				}

				$key = $entry['keys'][$attribute['name']] ?? '';
				$fields[] = array('name' => $attribute['name'], 'attribute' => $attribute, 'child' => null, 'value' => $values[$key] ?? null);

				foreach (self::children($attribute) as $child) {
					$fields[] = array('name' => $attribute['name'].'_'.$child, 'attribute' => $attribute, 'child' => $child, 'value' => $values[$key.'_'.$child] ?? null);
				}
			}

			$result[] = array('group' => $group, 'index' => $index, 'values' => $fields);
		}

		return $result;
	}

	/**
	 * Setzt Werte und liefert den neuen Inhalt der Spalte.
	 *
	 * Eine Angabe ohne index meint die erste, zweite … Wiederholung in der
	 * Reihenfolge der Angaben. Zeigt der index genau hinter die letzte
	 * vorhandene, entsteht eine neue Wiederholung.
	 *
	 * @param array<string, mixed>                                         $schema  Aufbau des Elements
	 * @param array<string, mixed>                                         $data    Bisheriger Inhalt, leer bei einem neuen Element
	 * @param array<mixed>                                                 $input   Angaben mit group, index und fields
	 * @param callable(array<string, mixed>, string|null, mixed): mixed    $convert Prüft und wandelt einen Wert (Feld, Zusatzangabe, Wert);
	 *                                                                              wirft \InvalidArgumentException bei einem ungültigen
	 * @param callable(): string                                           $newKey  Erzeugt einen neuen Schlüssel
	 *
	 * @return array{data: array<string, mixed>, changes: list<array<string, mixed>>, errors: list<string>}
	 */
	public static function write(array $schema, array $data, array $input, callable $convert, callable $newKey): array
	{
		$values = (array) ($data['values'] ?? array());
		$entries = self::entries($schema, $data);
		$errors = array();
		$changes = array();
		$touched = array();
		$next = array();

		foreach ($entries as $position => $entry) {
			if (null !== $entry['group']) {
				$entries[$position] = self::complete($entry, $values, $data, $newKey);
			}
		}

		// Gruppen, die es im Element noch nicht gibt (neues Element oder später ergänzte Gruppe)
		foreach ($schema['groups'] as $group) {
			if (array() === self::positions($entries, $group['name'])) {
				$entry = array('group' => $group, 'raw' => array(), 'copy' => 0, 'keys' => array(), 'new' => true);
				$entries[] = self::complete($entry, $values, $data, $newKey);
			}
		}

		foreach (array_values($input) as $number => $item) {
			$name = \is_array($item) ? (string) ($item['group'] ?? '') : '';
			$group = self::find($schema['groups'], $name);

			if (null === $group || $group['locked']) {
				$errors[] = sprintf('Angabe %d: Die Gruppe „%s“ gibt es nicht; vorhanden sind %s.', $number + 1, $name, self::names($schema['groups']));
				continue;
			}

			$fields = $item['fields'] ?? null;

			if (!\is_array($fields)) {
				$errors[] = sprintf('%s: „fields“ fehlt.', $name);
				continue;
			}

			$index = isset($item['index']) ? (int) $item['index'] : ($next[$name] ?? 0);
			$next[$name] = $index + 1;
			$positions = self::positions($entries, $name);
			$label = sprintf('%s[%d]', $name, $index);

			if ($index < 0 || $index > \count($positions)) {
				$errors[] = sprintf('%s: gibt es nicht; vorhanden sind %d, die nächste neue hat den index %d.', $label, \count($positions), \count($positions));
				continue;
			}

			if ($index === \count($positions)) {
				if (!$group['repeatable']) {
					$errors[] = sprintf('%s: Diese Gruppe lässt sich nicht wiederholen.', $label);
					continue;
				}

				$copy = 1 + max(array_map(static fn (int $position): int => $entries[$position]['copy'], $positions));
				$entry = array('group' => $group, 'raw' => array(), 'copy' => $copy, 'keys' => array(), 'new' => true);
				$position = end($positions) + 1;
				array_splice($entries, $position, 0, array(self::complete($entry, $values, $data, $newKey)));

				// Positionen hinter der Einfügestelle sind um eins gerückt
				$touched = array_map(static fn (int $value): int => $value >= $position ? $value + 1 : $value, $touched);
			} else {
				$position = $positions[$index];
			}

			$touched[] = $position;

			foreach ($fields as $field => $value) {
				$field = (string) $field;
				[$attribute, $child] = self::resolve($group, $field);

				if (null === $attribute || $attribute['locked']) {
					$errors[] = sprintf('%s.%s: Das Feld gibt es nicht; vorhanden sind %s.', $label, $field, self::names($group['attributes']));
					continue;
				}

				if (!self::hasValue($attribute)) {
					$errors[] = sprintf('%s.%s: ist nur ein Hinweistext im Backend.', $label, $field);
					continue;
				}

				try {
					$stored = $convert($attribute, $child, $value);
				} catch (\InvalidArgumentException $exception) {
					$errors[] = sprintf('%s.%s: %s', $label, $field, $exception->getMessage());
					continue;
				}

				$key = $entries[$position]['keys'][$attribute['name']].(null === $child ? '' : '_'.$child);
				$old = $values[$key] ?? '';

				if ($old !== $stored && !(\is_scalar($old) && \is_scalar($stored) && (string) $old === (string) $stored)) {
					$changes[] = array('group' => $name, 'index' => $index, 'field' => $field, 'attribute' => $attribute, 'child' => $child, 'old' => $old, 'new' => $stored);
					$values[$key] = $stored;
				}
			}
		}

		$errors = array_merge($errors, self::missing($entries, $values, $touched));

		return array('data' => self::assemble($schema, $data, $entries, $values), 'changes' => $changes, 'errors' => $errors);
	}

	/**
	 * Ordnet die gespeicherten Gruppen dem Schema zu.
	 *
	 * Zuerst nach dem Alias, wie die Ausgabe im Frontend; IDs stimmen nach
	 * einem Theme-Import nicht immer. Unbekannte Gruppen bekommen group null.
	 *
	 * @param array<string, mixed> $schema Aufbau des Elements
	 * @param array<string, mixed> $data   Inhalt der Spalte
	 *
	 * @return list<array{group: array<string, mixed>|null, raw: array<string, mixed>, copy: int, keys: array<string, string>, new: bool}>
	 */
	private static function entries(array $schema, array $data): array
	{
		$entries = array();

		foreach ((array) ($data['groups'] ?? array()) as $raw) {
			if (!\is_array($raw)) {
				continue;
			}

			$alias = (string) ($raw['group_alias'] ?? '');
			$group = null;

			foreach ($schema['groups'] as $candidate) {
				if ('' !== $alias ? $candidate['alias'] === $alias : $candidate['id'] === (int) ($raw['group_id'] ?? 0)) {
					$group = $candidate;
					break;
				}
			}

			$copy = !empty($raw['isCopy']) || !empty($raw['is_copy']) ? max(1, (int) ($raw['numCopy'] ?? 1)) : 0;
			$keys = array();

			foreach ((array) ($raw['attributes'] ?? array()) as $item) {
				$name = explode('#', (string) ($item['alias'] ?? ''))[0];

				foreach ($group['attributes'] ?? array() as $attribute) {
					if ('' !== $name ? $attribute['alias'] === $name : $attribute['id'] === (int) ($item['id'] ?? 0)) {
						$keys[$attribute['name']] = (string) ($item['uuid'] ?? '');
						break;
					}
				}
			}

			$entries[] = array('group' => $group, 'raw' => $raw, 'copy' => $copy, 'keys' => array_filter($keys, static fn (string $key): bool => '' !== $key), 'new' => false);
		}

		return $entries;
	}

	/**
	 * Gibt jedem Feld einer Gruppe seinen Schlüssel und neuen Gruppen ihre Vorgaben.
	 *
	 * Die erste Gruppe nutzt die Schlüssel aus der Felddefinition, denn nur
	 * diese liest die Backend-Maske. Weicht das Gespeicherte davon ab (nach
	 * einem Import), ziehen die Werte um.
	 *
	 * @param array<string, mixed> $entry  Gruppe aus entries()
	 * @param array<string, mixed> $values Werte, werden ergänzt
	 * @param array<string, mixed> $data   Bisheriger Inhalt der Spalte
	 * @param callable(): string   $newKey Erzeugt einen Schlüssel
	 *
	 * @return array<string, mixed> Die Gruppe mit vollständigen Schlüsseln
	 */
	private static function complete(array $entry, array &$values, array $data, callable $newKey): array
	{
		foreach ($entry['group']['attributes'] as $attribute) {
			$name = $attribute['name'];
			$current = $entry['keys'][$name] ?? '';

			if (0 === $entry['copy']) {
				$key = $attribute['uuid'];
			} elseif ('' !== $current) {
				$key = $current;
			} else {
				$key = $entry['new'] ? $newKey() : (string) (($data['clones'][$attribute['id']][$entry['copy']] ?? '') ?: $newKey());
			}

			$entry['keys'][$name] = $key;

			if (!self::hasValue($attribute)) {
				continue;
			}

			if ('' !== $current && $current !== $key) {
				foreach (array_merge(array(''), array_map(static fn (string $child): string => '_'.$child, self::children($attribute))) as $suffix) {
					if (\array_key_exists($current.$suffix, $values)) {
						$values[$key.$suffix] = $values[$current.$suffix];
					}
				}
			}

			if (!\array_key_exists($key, $values)) {
				$values[$key] = $entry['new'] ? self::defaultValue($attribute) : '';

				foreach (self::children($attribute) as $child) {
					$values[$key.'_'.$child] ??= 'size' === $child ? array('', '', '') : '';
				}
			}
		}

		return $entry;
	}

	/**
	 * Liefert den Wert, den die Backend-Maske ohne Eingabe absenden würde.
	 *
	 * @param array<string, mixed> $attribute Feld aus dem Schema
	 *
	 * @return mixed Vorgabe des Feldes, bei Auswahlfeldern ohne leere Option die erste
	 */
	private static function defaultValue(array $attribute)
	{
		if ('headline' === $attribute['type']) {
			return array('unit' => (string) (array_values((array) $attribute['options'])[0] ?? 'h1'), 'value' => '');
		}

		if ('select' === $attribute['type'] && !$attribute['multiple'] && !$attribute['blank'] && !$attribute['radio']) {
			return (string) (self::optionValues($attribute)[0] ?? '');
		}

		if (\in_array($attribute['type'], array('text', 'textarea'), true)) {
			return (string) $attribute['default'];
		}

		return 'checkbox' === $attribute['type'] && $attribute['default'] ? '1' : '';
	}

	/**
	 * Liefert die erlaubten Werte eines Auswahlfeldes.
	 *
	 * @param array<string, mixed> $attribute Feld aus dem Schema
	 *
	 * @return list<string> Die Werte ohne Beschriftung
	 */
	public static function optionValues(array $attribute): array
	{
		$values = array();

		foreach ((array) $attribute['options'] as $option) {
			$values[] = (string) (\is_array($option) ? ($option['value'] ?? '') : $option);
		}

		return $values;
	}

	/**
	 * Sucht leere Pflichtfelder in neuen und geänderten Gruppen.
	 *
	 * @param list<array<string, mixed>> $entries Gruppen des Elements
	 * @param array<string, mixed>       $values  Neue Werte
	 * @param list<int>                  $touched Positionen der geänderten Gruppen
	 *
	 * @return list<string> Meldungen
	 */
	private static function missing(array $entries, array $values, array $touched): array
	{
		$errors = array();
		$count = array();

		foreach ($entries as $position => $entry) {
			if (null === $entry['group']) {
				continue;
			}

			$name = $entry['group']['name'];
			$index = $count[$name] ?? 0;
			$count[$name] = $index + 1;

			if ($entry['group']['locked'] || (!$entry['new'] && !\in_array($position, $touched, true))) {
				continue;
			}

			foreach ($entry['group']['attributes'] as $attribute) {
				if (!$attribute['mandatory'] || $attribute['locked'] || !self::hasValue($attribute)) {
					continue;
				}

				$value = $values[$entry['keys'][$attribute['name']]] ?? '';

				if ('headline' === $attribute['type'] && \is_array($value)) {
					$value = $value['value'] ?? '';
				}

				if (\is_array($value) ? array() === $value : '' === trim((string) $value)) {
					$errors[] = sprintf('%s[%d].%s: Pflichtfeld ist leer.', $name, $index, $attribute['name']);
				}
			}
		}

		return $errors;
	}

	/**
	 * Baut den Inhalt der Spalte zusammen.
	 *
	 * @param array<string, mixed>       $schema  Aufbau des Elements
	 * @param array<string, mixed>       $data    Bisheriger Inhalt
	 * @param list<array<string, mixed>> $entries Gruppen des Elements
	 * @param array<string, mixed>       $values  Neue Werte
	 *
	 * @return array<string, mixed> Der neue Inhalt
	 */
	private static function assemble(array $schema, array $data, array $entries, array $values): array
	{
		$groups = array();
		$clones = (array) ($data['clones'] ?? array());
		$uuids = array_values((array) ($data['uuids'] ?? array()));

		foreach ($entries as $entry) {
			if (null === $entry['group']) {
				$groups[] = $entry['raw'];
				continue;
			}

			$group = $entry['group'];
			$copy = $entry['copy'];
			$attributes = array();

			foreach ($group['attributes'] as $attribute) {
				$key = $entry['keys'][$attribute['name']];
				$attributes[] = array('uuid' => $key, 'id' => $attribute['id'], 'alias' => $attribute['alias'].($copy > 0 ? '#'.$copy : ''));
				$uuids[] = $key;

				if ($copy > 0) {
					$clones[$attribute['id']][$copy] = $key;
				}
			}

			$item = array('ident' => $group['id'].'_'.$copy, 'group_id' => $group['id'], 'group_alias' => $group['alias'], 'attributes' => $attributes);

			if ($copy > 0) {
				$item += array('isCopy' => 1, 'pgroup' => $group['id'], 'numCopy' => $copy);
			}

			$groups[] = $item;
		}

		$data['values'] = $values;
		$data['groups'] = $groups;
		$data['clones'] = $clones;
		$data['tstamp'] = $schema['tstamp'];
		$data['alias'] = $schema['alias'];
		$data['uuids'] = array_values(array_unique($uuids));
		$data['customelement'] = $schema['id'];

		return $data;
	}

	/**
	 * Liefert die Positionen aller Gruppen eines Namens.
	 *
	 * @param list<array<string, mixed>> $entries Gruppen des Elements
	 * @param string                     $name    Name der Gruppe
	 *
	 * @return list<int> Positionen in $entries
	 */
	private static function positions(array $entries, string $name): array
	{
		return array_keys(array_filter($entries, static fn (array $entry): bool => null !== $entry['group'] && $entry['group']['name'] === $name));
	}

	/**
	 * Findet das Feld zu einem Namen, auch „bild_alt“ für eine Zusatzangabe.
	 *
	 * @param array<string, mixed> $group Gruppe aus dem Schema
	 * @param string               $name  Feldname
	 *
	 * @return array{0: array<string, mixed>|null, 1: string|null} Feld und Zusatzangabe
	 */
	private static function resolve(array $group, string $name): array
	{
		$attribute = self::find($group['attributes'], $name);

		if (null !== $attribute) {
			return array($attribute, null);
		}

		foreach ($group['attributes'] as $attribute) {
			foreach (self::children($attribute) as $child) {
				if ($attribute['name'].'_'.$child === $name) {
					return array($attribute, $child);
				}
			}
		}

		return array(null, null);
	}

	/**
	 * Sucht eine Gruppe oder ein Feld nach dem Namen.
	 *
	 * @param list<array<string, mixed>> $items Gruppen oder Felder
	 * @param string                     $name  Name
	 *
	 * @return array<string, mixed>|null Der Eintrag
	 */
	private static function find(array $items, string $name): ?array
	{
		foreach ($items as $item) {
			if ($item['name'] === $name) {
				return $item;
			}
		}

		return null;
	}

	/**
	 * Zählt die zugänglichen Namen für eine Fehlermeldung auf.
	 *
	 * @param list<array<string, mixed>> $items Gruppen oder Felder
	 *
	 * @return string Etwa „kategorie, eintrag“
	 */
	private static function names(array $items): string
	{
		return implode(', ', array_column(array_filter($items, static fn (array $item): bool => !$item['locked']), 'name')) ?: 'keine';
	}
}
