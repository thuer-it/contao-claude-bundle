<?php

declare(strict_types=1);

/*
 * Claude-Bundle: Contao als MCP-Server für Claude.
 *
 * @license LGPL-3.0-or-later
 */

namespace Schachbulle\ContaoClaudeBundle\Tests\Data;

use Contao\BackendUser;
use Doctrine\DBAL\Connection;
use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\TestCase;
use Schachbulle\ContaoClaudeBundle\Data\CustomElements;
use Schachbulle\ContaoClaudeBundle\Data\RecordFormatter;
use Schachbulle\ContaoClaudeBundle\Security\Permissions;
use Schachbulle\ContaoClaudeBundle\Write\ValueConverter;

/**
 * Prüft Lesen und Schreiben von PCT CustomElements an einer nachgestellten Speisekarte.
 */
class CustomElementsTest extends TestCase
{
	private const UUID = 'bf3da63a-4e5f-11e6-a1db-846f9ecd2861';

	protected function setUp(): void
	{
		$GLOBALS['BE_FFL']['pct_customelement'] = 'x';
	}

	protected function tearDown(): void
	{
		unset($GLOBALS['BE_FFL']['pct_customelement']);
	}

	/**
	 * Ohne die Erweiterung gibt es keine Elementtypen und keine Datenbankabfrage.
	 */
	public function testWithoutExtension(): void
	{
		unset($GLOBALS['BE_FFL']['pct_customelement']);
		$connection = $this->createMock(Connection::class);
		$connection->expects($this->never())->method($this->anything());
		$elements = new CustomElements($connection, $this->createMock(Permissions::class), $this->createMock(RecordFormatter::class), $this->createMock(ValueConverter::class));

		$this->assertFalse($elements->isInstalled());
		$this->assertNull($elements->getSchema('menu'));
	}

	/**
	 * Gelesen wird entlang der Gruppen; verwaiste Werte erscheinen nicht.
	 */
	public function testReadsGroupsInOrder(): void
	{
		$elements = $this->elements();
		$groups = $elements->readValues($elements->requireSchema('menu'), serialize($this->stored()));

		$this->assertSame(array(
			array('group' => 'category', 'index' => 0, 'fields' => array('headline' => 'Suppen')),
			array('group' => 'item', 'index' => 0, 'fields' => array('name' => 'Rindsuppe', 'allergens' => array('A', 'C'), 'price' => '4,20')),
			array('group' => 'item', 'index' => 1, 'fields' => array('name' => 'Knödel', 'image' => array('uuid' => self::UUID, 'path' => 'files/a.jpg'), 'image_alt' => 'Teller')),
		), $groups);
	}

	/**
	 * Nur das genannte Feld ändert sich, alles Übrige bleibt Byte für Byte.
	 */
	public function testUpdatesOnlyGivenFields(): void
	{
		$elements = $this->elements();
		$before = $this->stored();
		$plan = $elements->plan($elements->requireSchema('menu'), serialize($before), array(array('group' => 'item', 'index' => 1, 'fields' => array('price' => '5'))));
		$after = unserialize($plan['column']);

		$this->assertSame(array(array('group' => 'item', 'index' => 1, 'field' => 'price', 'old' => '', 'new' => '5')), $plan['changes']);
		$this->assertSame('5', $after['values']['copyprice']);
		unset($after['values']['copyprice'], $before['values']['copyprice']);

		foreach ($before['values'] as $key => $value) {
			$this->assertSame($value, $after['values'][$key], $key);
		}

		$this->assertSame($before['groups'], $after['groups']);
		$this->assertSame($before['clones'], $after['clones']);
		$this->assertSame($before['uuids'], $after['uuids']);
	}

	/**
	 * Eine weitere Wiederholung bekommt eigene Schlüssel und einen freien Zähler.
	 */
	public function testAppendsRepetition(): void
	{
		$elements = $this->elements();
		$stored = $this->stored();
		$stored['groups'][2]['numCopy'] = 4;
		$stored['groups'][2]['ident'] = '20_4';
		$schema = $elements->requireSchema('menu');
		$plan = $elements->plan($schema, serialize($stored), array(array('group' => 'item', 'index' => 2, 'fields' => array('name' => 'Neu', 'allergens' => 'G'))));
		$data = unserialize($plan['column']);
		$new = $data['groups'][3];

		$this->assertSame('20_5', $new['ident']);
		$this->assertSame(array(1, 20, 5), array($new['isCopy'], $new['pgroup'], $new['numCopy']));
		$this->assertSame('name#5', $new['attributes'][0]['alias']);

		foreach ($new['attributes'] as $attribute) {
			$this->assertMatchesRegularExpression('/^[a-z][a-z0-9]{15}$/', $attribute['uuid']);
			$this->assertSame($attribute['uuid'], $data['clones'][$attribute['id']][5]);
			$this->assertContains($attribute['uuid'], $data['uuids']);
		}

		$this->assertSame(array('name' => 'Neu', 'allergens' => array('G'), 'align' => 'left'), $elements->readValues($schema, $plan['column'])[3]['fields']);
	}

	/**
	 * Mehrere Einträge ohne index legen bei einem neuen Element Wiederholungen an.
	 */
	public function testCreates(): void
	{
		$elements = $this->elements();
		$schema = $elements->requireSchema('menu');
		$plan = $elements->plan($schema, null, array(
			array('group' => 'item', 'fields' => array('name' => 'A', 'image' => 'files/a.jpg')),
			array('group' => 'item', 'fields' => array('name' => 'B')),
			array('group' => 'category', 'fields' => array('headline' => 'Neu')),
		));
		$data = unserialize($plan['column']);

		$this->assertSame(array('10_0', '20_0', '20_1'), array_column($data['groups'], 'ident'));
		$this->assertSame(array(1, 1234, 'menu'), array($data['customelement'], $data['tstamp'], $data['alias']));
		$this->assertSame('A', $data['values']['uname']);
		$this->assertSame(self::UUID, $data['values']['uimage']);
		// Auswahl ohne leere Option: wie im Backend-Formular die erste
		$this->assertSame('left', $data['values']['ualign']);
	}

	/**
	 * Nach einem Import weichen IDs und Schlüssel ab; zugeordnet wird nach Alias.
	 */
	public function testMovesValuesOfImportedElement(): void
	{
		$elements = $this->elements();
		$stored = $this->stored();
		$stored['groups'][0]['group_id'] = '777';
		$stored['groups'][0]['attributes'][0] = array('uuid' => 'foreign', 'id' => '888', 'alias' => 'headline');
		$stored['values']['foreign'] = 'Importiert';
		$schema = $elements->requireSchema('menu');

		$this->assertSame('Importiert', $elements->readValues($schema, serialize($stored))[0]['fields']['headline']);

		$data = unserialize($elements->plan($schema, serialize($stored), array(array('group' => 'item', 'fields' => array('price' => '1'))))['column']);

		$this->assertSame(10, $data['groups'][0]['group_id']);
		$this->assertSame('uheadline', $data['groups'][0]['attributes'][0]['uuid']);
		$this->assertSame('Importiert', $data['values']['uheadline']);
	}

	/**
	 * Alle Fehler kommen gesammelt.
	 */
	public function testRejects(): void
	{
		$elements = $this->elements();

		try {
			$elements->plan($elements->requireSchema('menu'), serialize($this->stored()), array(
				array('group' => 'nope', 'fields' => array()),
				array('group' => 'category', 'index' => 1, 'fields' => array('headline' => 'x')),
				array('group' => 'item', 'index' => 9, 'fields' => array()),
				array('group' => 'item', 'index' => 0, 'fields' => array('name' => '', 'allergens' => array('Z'), 'foo' => 1, 'price' => array('a'))),
			));
			$this->fail('Keine Ausnahme');
		} catch (ToolCallException $exception) {
			foreach (array('„nope“ gibt es nicht', 'category[1]: Diese Gruppe lässt sich nicht wiederholen', 'item[9]: gibt es nicht', '„Z“ ist keine Option', 'item[0].foo: Das Feld gibt es nicht', 'item[0].price: Erwartet einen einzelnen Wert', 'item[0].name: Pflichtfeld ist leer') as $message) {
				$this->assertStringContainsString($message, $exception->getMessage());
			}
		}
	}

	/**
	 * Geschützte Felder sieht und ändert nur die freigegebene Gruppe; sie bleiben erhalten.
	 */
	public function testProtectedField(): void
	{
		$elements = $this->elements(false);
		$schema = $elements->requireSchema('menu');

		$this->assertArrayNotHasKey('price', $elements->readValues($schema, serialize($this->stored()))[1]['fields']);

		$data = unserialize($elements->plan($schema, serialize($this->stored()), array(array('group' => 'item', 'fields' => array('name' => 'X'))))['column']);
		$this->assertSame('4,20', $data['values']['uprice']);

		$this->expectException(ToolCallException::class);
		$elements->plan($schema, serialize($this->stored()), array(array('group' => 'item', 'fields' => array('price' => '9'))));
	}

	/**
	 * @return array<string, mixed> Ein Element mit einer Kategorie und zwei Einträgen
	 */
	private function stored(): array
	{
		$ids = array('name' => 21, 'allergens' => 22, 'price' => 23, 'image' => 24, 'align' => 25);
		$first = $copy = array();

		foreach ($ids as $alias => $id) {
			$first[] = array('uuid' => 'u'.$alias, 'id' => $id, 'alias' => $alias);
			$copy[] = array('uuid' => 'copy'.$alias, 'id' => $id, 'alias' => $alias.'#1');
		}

		return array(
			'values' => array(
				'orphan' => 'alt', 'uheadline' => 'Suppen',
				'uname' => 'Rindsuppe', 'uallergens' => array('A', 'C'), 'uprice' => '4,20', 'uimage' => '', 'uimage_alt' => '', 'ualign' => '',
				'copyname' => 'Knödel', 'copyallergens' => '', 'copyprice' => '', 'copyimage' => self::UUID, 'copyimage_alt' => 'Teller', 'copyalign' => '',
			),
			'groups' => array(
				array('ident' => '10_0', 'group_id' => 10, 'group_alias' => 'category', 'attributes' => array(array('uuid' => 'uheadline', 'id' => 11, 'alias' => 'headline'))),
				array('ident' => '20_0', 'group_id' => 20, 'group_alias' => 'item', 'attributes' => $first),
				array('ident' => '20_1', 'group_id' => 20, 'group_alias' => 'item', 'attributes' => $copy, 'isCopy' => 1, 'pgroup' => 20, 'numCopy' => 1),
			),
			'clones' => array(21 => array(1 => 'copyname'), 22 => array(1 => 'copyallergens'), 23 => array(1 => 'copyprice'), 24 => array(1 => 'copyimage'), 25 => array(1 => 'copyalign')),
			'tstamp' => 1000,
			'alias' => 'menu',
			'uuids' => array('uheadline', 'uname', 'uallergens', 'uprice', 'uimage', 'ualign', 'copyname', 'copyallergens', 'copyprice', 'copyimage', 'copyalign'),
			'version' => '6.0.4',
			'customelement' => 1,
		);
	}

	/**
	 * @param bool $admin Angemeldet als Administrator statt als Redakteur ohne passende Gruppe
	 */
	private function elements(bool $admin = true): CustomElements
	{
		$group = array('tstamp' => 1, 'published' => 1, 'protected' => '');
		$field = array('tstamp' => 1, 'published' => 1, 'protected' => '', 'type' => 'text');
		$option = static fn (string $value): array => array('value' => $value, 'label' => 'Option '.$value);

		$tables = array(
			'tl_pct_customelement_group' => array(1 => array(
				$group + array('id' => 10, 'alias' => 'category', 'title' => 'Kategorie', 'allowCopy' => ''),
				$group + array('id' => 20, 'alias' => 'item', 'title' => 'Eintrag', 'allowCopy' => '1'),
			)),
			'tl_pct_customelement_attribute' => array(
				10 => array($field + array('id' => 11, 'uuid' => 'uheadline', 'alias' => 'headline', 'title' => 'Titel')),
				20 => array(
					$field + array('id' => 21, 'uuid' => 'uname', 'alias' => 'name', 'title' => 'Name', 'eval_mandatory' => 1),
					array('type' => 'checkboxMenu') + $field + array('id' => 22, 'uuid' => 'uallergens', 'alias' => 'allergens', 'title' => 'Allergene', 'options' => serialize(array_map($option, array('A', 'C', 'G')))),
					array('protected' => 1, 'user_groups' => serialize(array('7'))) + $field + array('id' => 23, 'uuid' => 'uprice', 'alias' => 'price', 'title' => 'Preis'),
					array('type' => 'image') + $field + array('id' => 24, 'uuid' => 'uimage', 'alias' => 'image', 'title' => 'Bild', 'options' => serialize(array('alt'))),
					array('type' => 'select') + $field + array('id' => 25, 'uuid' => 'ualign', 'alias' => 'align', 'title' => 'Ausrichtung', 'options' => serialize(array_map($option, array('left', 'right')))),
				),
			),
		);

		$connection = $this->createMock(Connection::class);
		$connection->method('fetchAssociative')->willReturn(array('id' => 1, 'alias' => 'menu', 'title' => 'Speisekarte', 'tstamp' => 1234, 'isCTE' => 1, 'isWrapper' => '', 'protected' => ''));
		$connection->method('fetchAllAssociative')->willReturnCallback(static function (string $sql, array $params) use ($tables): array {
			preg_match('/FROM (\w+)/', $sql, $match);

			return $tables[$match[1]][$params[0]];
		});

		$user = (new \ReflectionClass(BackendUser::class))->newInstanceWithoutConstructor();
		$user->groups = array('3');

		$permissions = $this->createMock(Permissions::class);
		$permissions->method('isAdmin')->willReturn($admin);
		$permissions->method('getUser')->willReturn($user);

		$formatter = $this->createMock(RecordFormatter::class);
		$formatter->method('describeFile')->willReturn(array('uuid' => self::UUID, 'path' => 'files/a.jpg'));

		$converter = $this->createMock(ValueConverter::class);
		$converter->method('toPost')->willReturn(self::UUID);

		return new CustomElements($connection, $permissions, $formatter, $converter);
	}
}
