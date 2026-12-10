<?php
/******************************************************

  CM23 Spielplan 2 Saisons | 08.12.2026 | Revision 1
  Korrektur der laufenden Saison: offene Liga- und Pokalspiele ins neue Raster legen.

  Liga:  Sa/Mo bzw. So/Di (Muster je Liga), ein Spieltag an einem Tag, Anstoßzeit je Liga gestaffelt.
         Ligen mit mehr Restspieltagen als 2 x Wochen bekommen einzelne Wochen mit 3 (oder 4) Spieltagen.
  Pokale: nationaler Pokal Fr (je Land gestaffelt), CL + Libertadores Mi, EL + Sudamericana + Concacaf Do.
         Was im alten Plan in derselben Kalenderwoche lag, bleibt zusammen; Reihenfolge bleibt erhalten.
  Nur offene Spiele (nicht angepfiffen, nicht gesperrt, in der Zukunft) werden verschoben.

  Logging: error_log im Projektformat "Datum | LEVEL | SeasonRescheduleDataService | Meldung".

******************************************************/

class SeasonRescheduleDataService {

	const COMPONENT = 'SeasonRescheduleDataService';
	const CUTOFF_SECONDS = 7200;       // Spiele, die in den nächsten 2 Stunden beginnen, bleiben unberührt
	const MAX_SLOTS_PER_WEEK = 4;      // Sa, So, Mo, Di

	const CUP_TYPE_NATIONAL = 'national';
	const CUP_TYPE_WEDNESDAY = 'wednesday';
	const CUP_TYPE_THURSDAY = 'thursday';

	/* =====================================================
	 * Plan (ändert nichts)
	 * ===================================================== */

	/**
	 * Erstellt den kompletten Umplanungs-Plan.
	 *
	 * @param int $startFriday Freitag der ersten neuen Spielwoche (Ligaspiele ab dem Samstag danach)
	 * @param int $weeks Ligawochen ab Start; 0 = automatisch (größte Liga bis 24 Teams mit 2 Spieltagen pro Woche)
	 * @return array Plan mit 'leagues', 'cups', 'match_changes', 'round_changes', 'summary', 'load', 'errors', 'warnings'
	 */
	public static function buildPlan(WebSoccer $websoccer, DbConnection $db, $startFriday, $weeks = 0) {
		$prefix = $websoccer->getConfig('db_prefix');
		$now = $websoccer->getNowAsTimestamp();
		$cutoff = $now + self::CUTOFF_SECONDS;
		$startFriday = SeasonRolloverScheduleService::nextWeekday((int) $startFriday, 5, 0, 0);

		$plan = array(
			'start_friday' => $startFriday,
			'weeks' => 0,
			'leagues' => array(),
			'cups' => array(),
			'match_changes' => array(),
			'round_changes' => array(),
			'errors' => array(),
			'warnings' => array(),
			'summary' => array(),
			'load' => array()
		);

		if ($startFriday <= $now) {
			$plan['errors'][] = 'Der Start muss in der Zukunft liegen.';
			return $plan;
		}

		// ---------- Ligen ----------
		$leagues = self::loadOpenLeagueSeasons($websoccer, $db, $cutoff);
		$autoWeeks = 1;
		foreach ($leagues as $league) {
			if ($league['team_count'] <= 24) {
				$autoWeeks = max($autoWeeks, (int) ceil(count($league['matchdays']) / 2));
			}
		}
		$weeks = ((int) $weeks > 0) ? (int) $weeks : $autoWeeks;
		$plan['weeks'] = $weeks;
		$plan['auto_weeks'] = $autoWeeks;

		$planInput = array();
		foreach ($leagues as $league) {
			$planInput[] = array('league_id' => $league['league_id'], 'team_count' => $league['team_count']);
		}
		$slotPlan = SeasonRolloverScheduleService::buildLeagueSlotPlan($planInput);

		foreach ($leagues as $league) {
			$remaining = count($league['matchdays']);
			$slot = isset($slotPlan[(string) $league['league_id']]) ? $slotPlan[(string) $league['league_id']] : array('pattern' => 'A', 'hour' => 11, 'minute' => 0);
			$perWeek = max(1, min(self::MAX_SLOTS_PER_WEEK, (int) ceil($remaining / $weeks)));
			if ($perWeek < 2 && $remaining > $weeks) {
				$perWeek = 2;
			}
			if ($remaining > $weeks * self::MAX_SLOTS_PER_WEEK) {
				$plan['errors'][] = $league['league_name'] . ': ' . $remaining . ' Restspieltage passen nicht in ' . $weeks . ' Wochen.';
				continue;
			}
			if ($perWeek > 2) {
				$plan['warnings'][] = $league['league_name'] . ': ' . $remaining . ' Restspieltage in ' . $weeks . ' Wochen – einzelne Wochen mit ' . $perWeek . ' Spieltagen.';
			}

			$leagueRow = array(
				'league_id' => $league['league_id'],
				'league_name' => $league['league_name'],
				'team_count' => $league['team_count'],
				'pattern' => $slot['pattern'],
				'kickoff' => sprintf('%02d:%02d', $slot['hour'], $slot['minute']),
				'per_week' => $perWeek,
				'matchdays' => array()
			);

			$index = 0;
			foreach ($league['matchdays'] as $matchday => $matches) {
				$timestamp = self::getRescheduledLeagueTimestamp($startFriday, $index, $remaining, $weeks, $perWeek, $slot);
				$oldDates = array();
				foreach ($matches as $match) {
					$plan['match_changes'][(int) $match['id']] = array(
						'old' => (int) $match['datum'], 'new' => $timestamp,
						'home' => (int) $match['home_verein'], 'guest' => (int) $match['gast_verein'], 'type' => 'league'
					);
					$oldDates[date('d.m.Y', (int) $match['datum'])] = TRUE;
				}
				$leagueRow['matchdays'][] = array(
					'matchday' => (int) $matchday,
					'matches' => count($matches),
					'old' => implode(', ', array_keys($oldDates)),
					'new' => $timestamp
				);
				$index++;
			}
			$plan['leagues'][] = $leagueRow;
		}

		$leagueEnd = SeasonRolloverScheduleService::addDays($startFriday, ($weeks - 1) * 7 + 4, 23, 0);
		$nationalFinal = SeasonRolloverScheduleService::getNationalCupFinalTimestamp($leagueEnd);
		$plan['league_end'] = $leagueEnd;
		$plan['national_cup_final'] = $nationalFinal;

		// ---------- Pokale ----------
		self::planCups($websoccer, $db, $plan, $startFriday, $cutoff, $nationalFinal);

		// ---------- Doppelte Europapokal-Teilnahmen auf einen freien Pokaltag derselben Woche legen ----------
		self::resolveCupConflicts($websoccer, $db, $plan, $cutoff);

		// ---------- Prüfung: kein Team zweimal am selben Tag ----------
		self::checkTeamDayConflicts($websoccer, $db, $plan, $cutoff);

		// ---------- Last ----------
		$dayLoad = array();
		$hourLoad = array();
		foreach ($plan['match_changes'] as $change) {
			$day = date('Y-m-d', $change['new']);
			$hour = $day . ' ' . date('H', $change['new']);
			$dayLoad[$day] = isset($dayLoad[$day]) ? $dayLoad[$day] + 1 : 1;
			$hourLoad[$hour] = isset($hourLoad[$hour]) ? $hourLoad[$hour] + 1 : 1;
		}
		ksort($dayLoad);
		$plan['load'] = array(
			'days' => $dayLoad,
			'max_day' => count($dayLoad) ? max($dayLoad) : 0,
			'avg_day' => count($dayLoad) ? round(array_sum($dayLoad) / count($dayLoad)) : 0,
			'max_hour' => count($hourLoad) ? max($hourLoad) : 0
		);

		$leagueMatches = 0;
		$cupMatches = 0;
		foreach ($plan['match_changes'] as $change) {
			if ($change['type'] == 'league') {
				$leagueMatches++;
			} else {
				$cupMatches++;
			}
		}
		$plan['summary'] = array(
			'league_matches' => $leagueMatches,
			'cup_matches' => $cupMatches,
			'cup_rounds' => count($plan['round_changes']),
			'leagues' => count($plan['leagues']),
			'cups' => count($plan['cups'])
		);
		return $plan;
	}

	/**
	 * Termin eines Restspieltags. Mit 1–2 Spieltagen pro Woche wie im Saisonwechsel (Muster-Tage),
	 * mit 3–4 zusätzlich die übrigen Ligatage der Woche.
	 */
	public static function getRescheduledLeagueTimestamp($startFriday, $index, $remaining, $weeks, $perWeek, array $slot) {
		$perWeek = max(1, (int) $perWeek);
		if ($perWeek <= 2) {
			return SeasonRolloverScheduleService::getLeagueMatchdayTimestamp($startFriday, $index, $remaining, $weeks, $slot);
		}
		$slotCount = $perWeek * (int) $weeks;
		$slotIndex = ($remaining <= 1) ? $slotCount - 1 : (int) round($index * ($slotCount - 1) / ($remaining - 1));
		$offsets = self::getOffsetsForSlotsPerWeek($slot['pattern'], $perWeek);
		$week = (int) floor($slotIndex / $perWeek);
		return SeasonRolloverScheduleService::addDays($startFriday, $week * 7 + $offsets[$slotIndex % $perWeek], (int) $slot['hour'], (int) $slot['minute']);
	}

	public static function getOffsetsForSlotsPerWeek($pattern, $perWeek) {
		if ($perWeek >= 4) {
			return array(1, 2, 3, 4);
		}
		if ($perWeek == 3) {
			return ($pattern === SeasonRolloverScheduleService::LEAGUE_PATTERN_B) ? array(1, 2, 4) : array(1, 3, 4);
		}
		return SeasonRolloverScheduleService::getLeaguePatternOffsets($pattern);
	}

	/* =====================================================
	 * Ausführen
	 * ===================================================== */

	/**
	 * Erstellt ein Backup, schreibt alle Änderungen in einer Transaktion und sagt
	 * kollidierende Freundschaftsspiele ab. Der Plan wird hier neu berechnet (nicht aus dem Formular übernommen).
	 */
	public static function apply(WebSoccer $websoccer, DbConnection $db, $startFriday, $weeks = 0, $skipBackup = FALSE) {
		$plan = self::buildPlan($websoccer, $db, $startFriday, $weeks);
		if (count($plan['errors'])) {
			throw new Exception('Umplanung nicht möglich: ' . implode(' ', $plan['errors']));
		}

		// Auf Shared Hosts kann das komplette Backup die Laufzeitgrenze sprengen. Dann vorher mit dem
		// eigenen Backup-Tool sichern und das interne Backup überspringen.
		$backupId = '';
		if (!$skipBackup) {
			$backup = SeasonRolloverWorkflowService::createBackup($websoccer, $db, 'reschedule_' . date('Ymd_His'));
			$backupId = is_array($backup) && isset($backup['id']) ? $backup['id'] : (string) $backup;
			self::log('INFO', 'backup created: ' . $backupId);
		} else {
			self::log('INFO', 'internal backup skipped (external backup confirmed by admin)');
		}

		// gleiche neue Termine zusammenfassen: ein UPDATE je Termin statt je Spiel
		$byDate = array();
		foreach ($plan['match_changes'] as $matchId => $change) {
			$byDate[(int) $change['new']][] = (int) $matchId;
		}

		$prefix = $websoccer->getConfig('db_prefix');
		$db->beginTransaction();
		try {
			foreach ($byDate as $timestamp => $matchIds) {
				foreach (array_chunk($matchIds, 500) as $chunk) {
					$db->executeQuery('UPDATE ' . $prefix . '_spiel SET datum = ' . (int) $timestamp
						. ' WHERE berechnet = \'0\' AND id IN (' . implode(',', array_map('intval', $chunk)) . ')');
				}
			}
			foreach ($plan['round_changes'] as $roundId => $change) {
				$columns = array('firstround_date' => (int) $change['first_new']);
				if ((int) $change['second_new'] > 0) {
					$columns['secondround_date'] = (int) $change['second_new'];
				}
				$db->queryUpdate($columns, $prefix . '_cup_round', 'id = %d', (int) $roundId);
			}
			$db->commit();
		} catch (Exception $e) {
			$db->rollback();
			self::log('ERROR', 'apply failed, rolled back: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
			throw $e;
		}

		$cancelled = 0;
		if (class_exists('FriendlyMatchDataService')) {
			try {
				$cancelled = (int) FriendlyMatchDataService::cancelConflictingFriendlies($websoccer, $db);
			} catch (Exception $e) {
				self::log('WARNING', 'cancelling friendlies failed: ' . $e->getMessage());
			}
		}

		self::log('INFO', 'applied: league_matches=' . $plan['summary']['league_matches'] . ' cup_matches=' . $plan['summary']['cup_matches']
			. ' cup_rounds=' . $plan['summary']['cup_rounds'] . ' weeks=' . $plan['weeks'] . ' backup=' . $backupId);

		return array('plan' => $plan, 'backup_id' => $backupId, 'friendlies_cancelled' => $cancelled);
	}

	/* =====================================================
	 * SQL-Skript (für phpMyAdmin)
	 * ===================================================== */

	/**
	 * Erzeugt aus einem Plan ein SQL-Skript, das in phpMyAdmin ausgeführt werden kann.
	 * Es verschiebt nur Spiele, die beim Ausführen noch nicht angepfiffen und nicht berechnet sind.
	 * Kollidierende Freundschaftsspiele sagt der Cronjob danach automatisch ab.
	 */
	public static function buildSql(WebSoccer $websoccer, array $plan) {
		$prefix = $websoccer->getConfig('db_prefix');
		$lines = array();
		$lines[] = '-- CM23 Saison umplanen (neues Raster) – erzeugt am ' . date('d.m.Y H:i', $websoccer->getNowAsTimestamp());
		$lines[] = '-- Start ' . date('d.m.Y', $plan['start_friday']) . ', ' . (int) $plan['weeks'] . ' Ligawochen, letzter Ligatag '
			. date('d.m.Y', $plan['league_end']) . ', nationale Pokalfinals ' . date('d.m.Y', $plan['national_cup_final']);
		$lines[] = '-- ' . (int) $plan['summary']['league_matches'] . ' Ligaspiele, ' . (int) $plan['summary']['cup_matches'] . ' Pokalspiele, '
			. (int) $plan['summary']['cup_rounds'] . ' Pokalrunden.';
		$lines[] = '-- VORHER Backup machen. Bald nach dem Erzeugen ausführen (der Plan gilt für den Stand beim Erzeugen).';
		$lines[] = '-- Bereits angepfiffene oder berechnete Spiele werden nicht verändert.';
		$lines[] = '';
		$lines[] = '-- 1) Vorschau: offene Pflichtspiele vorher';
		$lines[] = "SELECT spieltyp, COUNT(*) AS offen, FROM_UNIXTIME(MIN(datum)) AS erstes, FROM_UNIXTIME(MAX(datum)) AS letztes FROM {$prefix}_spiel WHERE berechnet = '0' AND spieltyp <> 'Freundschaft' GROUP BY spieltyp;";
		$lines[] = '';
		$lines[] = 'START TRANSACTION;';
		$lines[] = '';
		$lines[] = '-- 2) Spiele verschieben (je neuer Termin ein UPDATE)';

		$byDate = array();
		foreach ($plan['match_changes'] as $matchId => $change) {
			$byDate[(int) $change['new']][] = (int) $matchId;
		}
		ksort($byDate);
		foreach ($byDate as $timestamp => $matchIds) {
			sort($matchIds);
			foreach (array_chunk($matchIds, 400) as $chunk) {
				$lines[] = "UPDATE {$prefix}_spiel SET datum = " . (int) $timestamp . " WHERE berechnet = '0' AND blocked = '0' AND (minutes IS NULL OR minutes < 1) AND id IN ("
					. implode(',', $chunk) . '); -- ' . date('D d.m.Y H:i', $timestamp);
			}
		}

		$lines[] = '';
		$lines[] = '-- 3) Künftige Pokalrunden-Termine';
		foreach ($plan['round_changes'] as $roundId => $change) {
			$set = 'firstround_date = ' . (int) $change['first_new'];
			if ((int) $change['second_new'] > 0) {
				$set .= ', secondround_date = ' . (int) $change['second_new'];
			}
			$lines[] = "UPDATE {$prefix}_cup_round SET " . $set . ' WHERE id = ' . (int) $roundId . '; -- '
				. str_replace(array("\r", "\n"), ' ', $change['cup'] . ' / ' . $change['round']);
		}

		$lines[] = '';
		$lines[] = 'COMMIT;';
		$lines[] = '';
		$lines[] = '-- 4) Kontrolle: offene Ligaspiele je Wochentag (erwartet nur Sa, So, Mo, Di) und Pokalspiele (erwartet nur Mi, Do, Fr)';
		$lines[] = "SELECT spieltyp, DAYNAME(FROM_UNIXTIME(datum)) AS tag, COUNT(*) AS spiele FROM {$prefix}_spiel WHERE berechnet = '0' AND spieltyp <> 'Freundschaft' AND datum > UNIX_TIMESTAMP() GROUP BY spieltyp, tag ORDER BY spieltyp, tag;";
		$lines[] = "SELECT FROM_UNIXTIME(MAX(datum)) AS letzter_ligatag FROM {$prefix}_spiel WHERE spieltyp = 'Ligaspiel' AND berechnet = '0';";
		$lines[] = '';
		return implode("\n", $lines);
	}

	/* =====================================================
	 * Hilfsfunktionen
	 * ===================================================== */

	private static function loadOpenLeagueSeasons(WebSoccer $websoccer, DbConnection $db, $cutoff) {
		$prefix = $websoccer->getConfig('db_prefix');
		$result = $db->querySelect(
			'S.id AS season_id, L.id AS league_id, L.name AS league_name, L.land AS country',
			$prefix . '_saison AS S INNER JOIN ' . $prefix . '_liga AS L ON L.id = S.liga_id',
			"S.beendet = '0' ORDER BY L.land, L.division, L.name",
			array()
		);
		$seasons = array();
		while ($row = $result->fetch_array()) {
			$seasons[] = $row;
		}
		$result->free();

		$leagues = array();
		foreach ($seasons as $season) {
			$matches = self::loadOpenMatches($websoccer, $db, "spieltyp = 'Ligaspiel' AND saison_id = " . (int) $season['season_id'], $cutoff);
			if (!count($matches)) {
				continue;
			}
			$matchdays = array();
			foreach ($matches as $match) {
				$matchdays[(int) $match['spieltag']][] = $match;
			}
			ksort($matchdays);

			$teams = $db->querySelect('COUNT(DISTINCT home_verein) AS hits', $prefix . '_spiel', "spieltyp = 'Ligaspiel' AND saison_id = %d", (int) $season['season_id']);
			$teamRow = $teams->fetch_array();
			$teams->free();

			$leagues[] = array(
				'season_id' => (int) $season['season_id'],
				'league_id' => (int) $season['league_id'],
				'league_name' => $season['country'] . ' / ' . $season['league_name'],
				'team_count' => $teamRow ? (int) $teamRow['hits'] : 0,
				'matchdays' => $matchdays
			);
		}
		return $leagues;
	}

	private static function loadOpenMatches(WebSoccer $websoccer, DbConnection $db, $condition, $cutoff) {
		$result = $db->querySelect(
			'id, spieltag, datum, home_verein, gast_verein, pokalname, pokalrunde, pokalgruppe',
			$websoccer->getConfig('db_prefix') . '_spiel',
			$condition . " AND berechnet = '0' AND blocked = '0' AND (minutes IS NULL OR minutes < 1) AND datum > %d ORDER BY datum, id",
			(int) $cutoff
		);
		$matches = array();
		while ($row = $result->fetch_array()) {
			$matches[] = $row;
		}
		$result->free();
		return $matches;
	}

	/**
	 * Art eines Pokals: national (Name = Land einer Liga), Mittwoch (CL, Libertadores), Donnerstag (EL, Sudamericana, Concacaf).
	 * Unbekannte Pokale werden nicht verschoben.
	 */
	public static function getCupType($cupName, array $countries) {
		$cupName = (string) $cupName;
		if (in_array($cupName, array('Champions League', 'Copa Libertadores'), TRUE)) {
			return self::CUP_TYPE_WEDNESDAY;
		}
		if (in_array($cupName, array('UEFA Euro League', 'Copa Sudamericana', 'CONCACAF Champions Cup'), TRUE)) {
			return self::CUP_TYPE_THURSDAY;
		}
		if (in_array($cupName, $countries, TRUE)) {
			return self::CUP_TYPE_NATIONAL;
		}
		return '';
	}

	private static function planCups(WebSoccer $websoccer, DbConnection $db, array &$plan, $startFriday, $cutoff, $nationalFinal) {
		$prefix = $websoccer->getConfig('db_prefix');

		// Länder und Teams je Land (für die gestaffelten Anstoßzeiten des nationalen Pokals)
		$countries = array();
		$teamsByCountry = array();
		$result = $db->querySelect('DISTINCT land AS country', $prefix . '_liga', 'land IS NOT NULL', array());
		while ($row = $result->fetch_array()) {
			if (strlen((string) $row['country'])) {
				$countries[] = (string) $row['country'];
			}
		}
		$result->free();

		// Gewicht für die Staffelung: offene Spiele je Pokal
		$result = $db->querySelect('pokalname, COUNT(*) AS hits', $prefix . '_spiel',
			"spieltyp = 'Pokalspiel' AND berechnet = '0' AND datum > %d GROUP BY pokalname", (int) $cutoff);
		while ($row = $result->fetch_array()) {
			$teamsByCountry[(string) $row['pokalname']] = 2 * (int) $row['hits'];
		}
		$result->free();

		$result = $db->querySelect('id, name', $prefix . '_cup', "archived = '0' ORDER BY name", array());
		$cups = array();
		while ($row = $result->fetch_array()) {
			$cups[] = $row;
		}
		$result->free();

		$kickoffInput = array();
		foreach ($cups as $cup) {
			if (self::getCupType($cup['name'], $countries) == self::CUP_TYPE_NATIONAL) {
				$kickoffInput[] = array('name' => $cup['name'], 'teams' => isset($teamsByCountry[$cup['name']]) ? $teamsByCountry[$cup['name']] : 0);
			}
		}
		$kickoffPlan = SeasonRolloverScheduleService::buildNationalCupKickoffPlan($kickoffInput);

		foreach ($cups as $cup) {
			$type = self::getCupType($cup['name'], $countries);

			// offene Spiele und künftige Rundentermine dieses Pokals
			$matches = self::loadOpenMatches($websoccer, $db, "spieltyp = 'Pokalspiel' AND pokalname = '" . self::escape($db, $cup['name']) . "'", $cutoff);
			$roundResult = $db->querySelect('id, name, firstround_date, secondround_date', $prefix . '_cup_round', 'cup_id = %d ORDER BY firstround_date, id', (int) $cup['id']);
			$rounds = array();
			while ($row = $roundResult->fetch_array()) {
				$rounds[] = $row;
			}
			$roundResult->free();

			$weekKeys = array();
			foreach ($matches as $match) {
				$weekKeys[self::weekKey($match['datum'])] = TRUE;
			}
			foreach ($rounds as $round) {
				foreach (array('firstround_date', 'secondround_date') as $field) {
					if ((int) $round[$field] > $cutoff) {
						$weekKeys[self::weekKey($round[$field])] = TRUE;
					}
				}
			}
			if (!count($weekKeys)) {
				continue;
			}
			if ($type === '') {
				$plan['warnings'][] = 'Pokal „' . $cup['name'] . '“ ist keinem Wochentag zugeordnet und wird nicht verschoben.';
				continue;
			}
			ksort($weekKeys);
			$weekList = array_keys($weekKeys);

			if ($type == self::CUP_TYPE_NATIONAL) {
				$weekday = SeasonRolloverScheduleService::WEEKDAY_NATIONAL_CUP;
				$hour = isset($kickoffPlan[$cup['name']]) ? (int) $kickoffPlan[$cup['name']] : SeasonRolloverScheduleService::CUP_KICKOFF_HOUR;
				$final = SeasonRolloverScheduleService::addDays($nationalFinal, 0, $hour, 0);
			} else {
				$weekday = ($type == self::CUP_TYPE_WEDNESDAY) ? SeasonRolloverScheduleService::WEEKDAY_CHAMPIONS_LEAGUE : SeasonRolloverScheduleService::WEEKDAY_EURO_LEAGUE;
				$hour = SeasonRolloverScheduleService::CUP_KICKOFF_HOUR;
				$final = SeasonRolloverScheduleService::getInternationalCupFinalTimestamp($nationalFinal, $weekday);
			}
			$start = SeasonRolloverScheduleService::nextWeekday($startFriday, $weekday, $hour, 0);

			try {
				$newDates = SeasonRolloverScheduleService::buildEvenlyDistributedCupRoundDates($start, $final, count($weekList), array(), array($weekday), $hour, 0);
			} catch (Exception $e) {
				$plan['errors'][] = 'Pokal „' . $cup['name'] . '“: ' . count($weekList) . ' Termine passen nicht zwischen ' . date('d.m.Y', $start) . ' und ' . date('d.m.Y', $final) . '.';
				continue;
			}
			$mapping = array();
			foreach ($weekList as $i => $key) {
				$mapping[$key] = (int) $newDates[$i];
			}

			foreach ($matches as $match) {
				$plan['match_changes'][(int) $match['id']] = array(
					'old' => (int) $match['datum'], 'new' => $mapping[self::weekKey($match['datum'])],
					'home' => (int) $match['home_verein'], 'guest' => (int) $match['gast_verein'], 'type' => 'cup'
				);
			}
			foreach ($rounds as $round) {
				$firstNew = ((int) $round['firstround_date'] > $cutoff) ? $mapping[self::weekKey($round['firstround_date'])] : 0;
				$secondNew = ((int) $round['secondround_date'] > $cutoff) ? $mapping[self::weekKey($round['secondround_date'])] : 0;
				if ($firstNew || $secondNew) {
					$plan['round_changes'][(int) $round['id']] = array(
						'cup' => $cup['name'], 'round' => $round['name'],
						'first_old' => (int) $round['firstround_date'], 'first_new' => $firstNew ? $firstNew : (int) $round['firstround_date'],
						'second_old' => (int) $round['secondround_date'], 'second_new' => $secondNew
					);
				}
			}

			$dates = array();
			foreach ($weekList as $key) {
				$dates[] = date('d.m.', $mapping[$key]);
			}
			$plan['cups'][] = array(
				'cup' => $cup['name'],
				'type' => $type,
				'kickoff' => sprintf('%02d:00', $hour),
				'open_matches' => count($matches),
				'dates' => implode(', ', $dates),
				'final' => end($newDates)
			);
		}
	}

	/**
	 * Ein Team spielt in zwei Pokalen, die auf denselben Wochentag fallen (z. B. EL und Sudamericana):
	 * eines der Spiele weicht in derselben Woche auf einen freien Pokaltag (Mi, Do, Fr) aus.
	 */
	private static function resolveCupConflicts(WebSoccer $websoccer, DbConnection $db, array &$plan, $cutoff) {
		$bookings = self::collectBookings($websoccer, $db, $plan, $cutoff);
		$moved = 0;
		foreach ($bookings as $key => $ids) {
			if (count($ids) < 2) {
				continue;
			}
			foreach (array_slice($ids, 1) as $matchId) {
				if (!isset($plan['match_changes'][$matchId]) || $plan['match_changes'][$matchId]['type'] != 'cup') {
					continue;
				}
				$change = $plan['match_changes'][$matchId];
				$dayKeyHome = $change['home'] . '_' . date('Y-m-d', $change['new']);
				$dayKeyGuest = $change['guest'] . '_' . date('Y-m-d', $change['new']);
				if ((!isset($bookings[$dayKeyHome]) || count($bookings[$dayKeyHome]) < 2) && (!isset($bookings[$dayKeyGuest]) || count($bookings[$dayKeyGuest]) < 2)) {
					continue;
				}
				$weekday = (int) date('N', $change['new']);
				foreach (SeasonRolloverScheduleService::getCupWeekdays() as $altWeekday) {
					if ($altWeekday == $weekday) {
						continue;
					}
					$candidate = SeasonRolloverScheduleService::addDays($change['new'], $altWeekday - $weekday);
					$day = date('Y-m-d', $candidate);
					if (isset($bookings[$change['home'] . '_' . $day]) || isset($bookings[$change['guest'] . '_' . $day])) {
						continue;
					}
					foreach (array($dayKeyHome, $dayKeyGuest) as $oldKey) {
						$bookings[$oldKey] = array_values(array_diff($bookings[$oldKey], array($matchId)));
					}
					$bookings[$change['home'] . '_' . $day] = array($matchId);
					$bookings[$change['guest'] . '_' . $day] = array($matchId);
					$plan['match_changes'][$matchId]['new'] = $candidate;
					$plan['warnings'][] = 'Spiel ' . $matchId . ' (' . $change['home'] . ' – ' . $change['guest'] . '): Team in zwei Pokalen am selben Tag, verlegt auf ' . date('d.m.Y', $candidate) . '.';
					$moved++;
					break;
				}
			}
		}
		if ($moved > 0) {
			self::log('INFO', 'cup conflicts resolved: ' . $moved);
		}
	}

	/** Team und Tag -> Liste der Pflichtspiele (geplante neue Termine und unveränderte offene Spiele). */
	private static function collectBookings(WebSoccer $websoccer, DbConnection $db, array $plan, $cutoff) {
		$bookings = array();
		foreach ($plan['match_changes'] as $matchId => $change) {
			$day = date('Y-m-d', $change['new']);
			$bookings[$change['home'] . '_' . $day][] = $matchId;
			$bookings[$change['guest'] . '_' . $day][] = $matchId;
		}
		$result = $db->querySelect('id, datum, home_verein, gast_verein', $websoccer->getConfig('db_prefix') . '_spiel', "spieltyp <> 'Freundschaft' AND berechnet = '0' AND datum > %d", (int) $cutoff - self::CUTOFF_SECONDS);
		while ($row = $result->fetch_array()) {
			if (isset($plan['match_changes'][(int) $row['id']])) {
				continue;
			}
			$day = date('Y-m-d', (int) $row['datum']);
			$bookings[$row['home_verein'] . '_' . $day][] = (int) $row['id'];
			$bookings[$row['gast_verein'] . '_' . $day][] = (int) $row['id'];
		}
		$result->free();
		return $bookings;
	}

	/**
	 * Prüft den Plan: kein Team darf nach der Umplanung zwei Pflichtspiele am selben Tag haben
	 * (berücksichtigt auch Spiele, die nicht verschoben werden).
	 */
	private static function checkTeamDayConflicts(WebSoccer $websoccer, DbConnection $db, array &$plan, $cutoff) {
		$bookings = self::collectBookings($websoccer, $db, $plan, $cutoff);

		$conflicts = 0;
		foreach ($bookings as $key => $ids) {
			if (count($ids) > 1) {
				$conflicts++;
				if ($conflicts <= 10) {
					list($team, $day) = explode('_', $key);
					$plan['errors'][] = 'Team ' . $team . ' hätte am ' . date('d.m.Y', strtotime($day)) . ' mehrere Pflichtspiele (Spiele ' . implode(', ', $ids) . ').';
				}
			}
		}
		if ($conflicts > 10) {
			$plan['errors'][] = '… insgesamt ' . $conflicts . ' Terminkonflikte.';
		}
	}

	private static function weekKey($timestamp) {
		return date('o-W', (int) $timestamp);
	}

	private static function escape(DbConnection $db, $value) {
		if (isset($db->connection) && is_object($db->connection) && method_exists($db->connection, 'real_escape_string')) {
			return $db->connection->real_escape_string((string) $value);
		}
		return str_replace("'", "''", (string) $value);
	}

	private static function log($level, $message) {
		error_log(date('Y-m-d H:i:s') . ' | ' . $level . ' | ' . self::COMPONENT . ' | ' . $message);
	}
}
?>
