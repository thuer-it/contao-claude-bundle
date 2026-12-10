<?php

declare(strict_types=1);

/*
 * Claude-Bundle: Contao als MCP-Server für Claude — lauffähig unter
 * Contao 4.13 und Contao 5.7.
 *
 * @license LGPL-3.0-or-later
 */

namespace Schachbulle\ContaoClaudeBundle\Tool;

use Doctrine\DBAL\Connection;
use Mcp\Exception\ToolCallException;
use Schachbulle\ContaoClaudeBundle\Data\TableAccess;

/**
 * newsletter_count: Zahl der Abonnenten je Verteiler.
 *
 * Die Tabelle tl_newsletter_recipients bleibt für Claude gesperrt, weil sie
 * E-Mail-Adressen enthält. Dieses Werkzeug liefert nur Zahlen – aktive,
 * inaktive und alle Abonnenten eines Verteilers –, nie einzelne Einträge.
 * Es gelten dieselben Rechte wie für die Verteiler selbst: Modul
 * „newsletter“ und die Verteilerfreigaben des Backend-Benutzers.
 */
class NewsletterCountTool extends AbstractReadTool
{
	/**
	 * @param TableAccess $tableAccess Prüft die Rechte auf die Verteiler
	 * @param Connection  $connection  Zählt die Abonnenten
	 */
	public function __construct(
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
		return 'newsletter_count';
	}

	/**
	 * Liefert den Anzeigenamen für die Oberfläche von Claude.
	 *
	 * @return string Der Titel
	 */
	public function getTitle(): string
	{
		return 'Abonnenten je Verteiler zählen';
	}

	/**
	 * Liefert die Beschreibung, nach der Claude entscheidet, wann es das
	 * Werkzeug nutzt.
	 *
	 * @return string Die Beschreibung
	 */
	public function getDescription(): string
	{
		return 'Zählt die Abonnenten der Newsletter-Verteiler: aktiv, inaktiv (meist nie bestätigte Anmeldungen) und gesamt. Liefert nur Zahlen, keine Adressen; die Abonnententabelle selbst bleibt gesperrt. Ohne channelId kommen alle Verteiler, die du sehen darfst.';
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
				'channelId' => array('type' => 'integer', 'minimum' => 1, 'description' => 'ID des Verteilers aus tl_newsletter_channel. Leer lassen für alle Verteiler.'),
			),
		);
	}

	/**
	 * Zählt die Abonnenten.
	 *
	 * @param int|null $channelId ID eines Verteilers, oder null für alle
	 *
	 * @return array<string, mixed> channels mit id, title, active, inactive, total
	 *                              und countedAt (Zeitpunkt der Zählung)
	 */
	public function __invoke(?int $channelId = null): array
	{
		$this->tableAccess->assertReadable('tl_newsletter_channel');

		$sql = 'SELECT id, title FROM tl_newsletter_channel';
		$where = array();
		$params = array();

		if (null !== $channelId) {
			if (!$this->tableAccess->canReadRow('tl_newsletter_channel', $channelId)) {
				throw new ToolCallException(sprintf('Den Verteiler %d gibt es nicht oder er liegt außerhalb deiner Verteilerfreigaben.', $channelId));
			}

			$where[] = 'id = ?';
			$params[] = $channelId;
		}

		$condition = $this->tableAccess->getRowCondition('tl_newsletter_channel');

		if (null !== $condition) {
			$where[] = '('.$condition[0].')';
			$params = array_merge($params, $condition[1]);
		}

		if ($where) {
			$sql .= ' WHERE '.implode(' AND ', $where);
		}

		$channels = $this->connection->fetchAllAssociative($sql.' ORDER BY title', $params);
		$result = array();

		if ($channels) {
			$ids = array_map(static fn (array $row): int => (int) $row['id'], $channels);
			$counts = array();

			// Nur Zahlen je Verteiler; Adressen verlassen die Datenbank nicht
			$rows = $this->connection->fetchAllAssociative(
				"SELECT pid, SUM(CASE WHEN active = '1' THEN 1 ELSE 0 END) AS active, COUNT(*) AS total FROM tl_newsletter_recipients WHERE pid IN (".implode(',', $ids).') GROUP BY pid'
			);

			foreach ($rows as $row) {
				$counts[(int) $row['pid']] = array((int) $row['active'], (int) $row['total']);
			}

			foreach ($channels as $channel) {
				[$active, $total] = $counts[(int) $channel['id']] ?? array(0, 0);
				$result[] = array(
					'id' => (int) $channel['id'],
					'title' => (string) $channel['title'],
					'active' => $active,
					'inactive' => $total - $active,
					'total' => $total,
				);
			}
		}

		return array(
			'channels' => $result,
			'countedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
		);
	}
}
