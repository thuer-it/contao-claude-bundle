<?php

declare(strict_types=1);

/*
 * Claude-Bundle: Contao als MCP-Server für Claude.
 *
 * @license LGPL-3.0-or-later
 */

namespace Schachbulle\ContaoClaudeBundle\Tests\Write;

use Contao\CoreBundle\Framework\ContaoFramework;
use PHPUnit\Framework\TestCase;
use Schachbulle\ContaoClaudeBundle\Security\Permissions;
use Schachbulle\ContaoClaudeBundle\Write\ValueConverter;

/**
 * Prüft die Schreibweise von Listenwerten für das Backend-Formular.
 */
class ValueConverterTest extends TestCase
{
	/**
	 * Optionszeilen (value, label) bleiben Listen, statt zum Text „Array“ zu werden.
	 */
	public function testKeepsOptionRows(): void
	{
		$rows = array(array('value' => 'A', 'label' => 'Gluten'), array('value' => 'B', 'label' => 'Krebstiere'));

		$this->assertSame($rows, $this->converter()->toPost('options', array('inputType' => 'checkboxWizard', 'eval' => array('multiple' => true)), $rows));
	}

	/**
	 * Einfache Mehrfachauswahl wird weiter zu Texten.
	 */
	public function testConvertsPlainLists(): void
	{
		$this->assertSame(array('1', '2'), $this->converter()->toPost('groups', array('inputType' => 'checkbox', 'eval' => array('multiple' => true)), array(1, 2)));
	}

	private function converter(): ValueConverter
	{
		return new ValueConverter($this->createMock(ContaoFramework::class), $this->createMock(Permissions::class));
	}
}
