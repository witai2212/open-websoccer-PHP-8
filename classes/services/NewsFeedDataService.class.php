<?php
/******************************************************

  CM23 – Erzählebene Paket 1 (News-Redaktion)

  Zentrale Stelle für automatisch erzeugte News:
  - entscheidet, ob eine News erscheint (Relevanz, CPU-Obergrenze, eine News pro Spiel)
  - speichert Ereignis, Kontext, Verein und Liga in <prefix>_news_meta
  - rendert Titel/Text beim Anzeigen in der Sprache des Lesers (Varianten aus modules/newsfeed)
  - räumt alte News nach Bereich auf (Liga/User länger, Welt kürzer)

  Logging: error_log() im Projektformat "Datum | LEVEL | Komponente | Meldung".
  Debug-Zusammenfassung pro Lauf, wenn die Einstellung newsfeed_debug = 1 ist.

******************************************************/

class NewsFeedDataService {

	const COMPONENT = 'NewsFeedDataService';

	const SCOPE_USER = 'user';
	const SCOPE_LEAGUE = 'league';
	const SCOPE_WORLD = 'world';

	const DEFAULT_CPU_MAX_PER_RUN = 3;
	const DEFAULT_WORLD_MAX_PER_RUN = 1;
	const DEFAULT_LEAGUE_RETENTION_DAYS = 30;
	const DEFAULT_WORLD_RETENTION_DAYS = 7;
	const HARD_CAP = 3000;
	const MAX_VARIANTS = 6;

	/** Grundwichtigkeit je Ereignis. User-Beteiligung gibt USER_BONUS dazu. */
	const USER_BONUS = 100;
	private static $_importance = array(
		'loss_streak_5' => 70,
		'derby_result_home_win' => 65,
		'derby_result_guest_win' => 65,
		'derby_result_draw' => 62,
		'derby_win' => 60,
		'derby_loss' => 60,
		'cup_upset_win' => 60,
		'cup_elimination_weaker' => 55,
		'board_crisis' => 55,
		'mood_low' => 50,
		'loss_streak_3' => 50,
		'mood_high' => 45,
		'win_streak_3' => 45,
		'big_loss' => 45,
		'mission_failed' => 45,
		'big_win' => 40,
		'mission_completed' => 40,
		'partnership' => 35,
		'trait_big_moment' => 35,
		'derby_preview' => 30,
		'badge_award' => 30
	);

	/** Ereignisse, die auch für reine CPU-Vereine erscheinen dürfen (nur Kipp-Momente). */
	private static $_cpuWhitelist = array(
		'mood_high', 'mood_low', 'loss_streak_5', 'cup_upset_win',
		'derby_result_home_win', 'derby_result_guest_win', 'derby_result_draw'
	);

	private static $_schemaDone = array();
	private static $_messagesLoaded = array();
	private static $_userLeagues = null;
	private static $_runStats = array('published' => 0, 'replaced' => 0, 'suppressed' => 0, 'cpu' => 0, 'world' => 0, 'errors' => 0);

	/* =====================================================
	 * Einstellungen
	 * ===================================================== */

	public static function isEnabled(WebSoccer $websoccer) {
		return self::getBooleanConfig($websoccer, 'newsfeed_enabled', TRUE);
	}

	private static function getOptionalConfig(WebSoccer $websoccer, $key, $default) {
		try {
			$value = $websoccer->getConfig($key);
		} catch (Exception $e) {
			return $default;
		}
		if ($value === null || $value === '') {
			return $default;
		}
		return $value;
	}

	private static function getBooleanConfig(WebSoccer $websoccer, $key, $default) {
		$value = self::getOptionalConfig($websoccer, $key, $default ? '1' : '0');
		return ($value === TRUE || $value === 1 || $value === '1');
	}

	private static function getIntConfig(WebSoccer $websoccer, $key, $default, $min) {
		$value = (int) self::getOptionalConfig($websoccer, $key, $default);
		return ($value < $min) ? (int) $default : $value;
	}

	/* =====================================================
	 * Schema
	 * ===================================================== */

	public static function ensureSchema(WebSoccer $websoccer, DbConnection $db) {
		$prefix = $websoccer->getConfig('db_prefix');
		if (isset(self::$_schemaDone[$prefix])) {
			return;
		}
		self::$_schemaDone[$prefix] = TRUE;

		$db->executeQuery('CREATE TABLE IF NOT EXISTS ' . $prefix . '_news_meta (
			news_id INT(10) NOT NULL,
			event_key VARCHAR(64) NOT NULL,
			source VARCHAR(32) NOT NULL DEFAULT \'\',
			scope ENUM(\'user\',\'league\',\'world\') NOT NULL DEFAULT \'world\',
			team_id INT(10) NOT NULL DEFAULT 0,
			team2_id INT(10) NOT NULL DEFAULT 0,
			liga_id SMALLINT(5) NOT NULL DEFAULT 0,
			match_id INT(10) NOT NULL DEFAULT 0,
			dedupe_key VARCHAR(64) NOT NULL DEFAULT \'\',
			importance SMALLINT(5) NOT NULL DEFAULT 0,
			context_data TEXT NULL,
			created_date INT(11) NOT NULL DEFAULT 0,
			PRIMARY KEY (news_id),
			KEY idx_newsmeta_dedupe (dedupe_key),
			KEY idx_newsmeta_team (team_id),
			KEY idx_newsmeta_team2 (team2_id),
			KEY idx_newsmeta_liga (liga_id),
			KEY idx_newsmeta_scope_date (scope, created_date)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci');
	}

	/* =====================================================
	 * Veröffentlichen
	 * ===================================================== */

	/**
	 * Veröffentlicht eine automatische News, wenn sie die Regeln besteht.
	 *
	 * @param array $item Schlüssel:
	 *   event (string, Pflicht)   – z. B. 'big_win', 'derby_preview'
	 *   source (string)           – z. B. 'fanpressure', 'rivalries', 'badges'
	 *   team_id, team2_id (int)   – beteiligte Vereine
	 *   match_id (int)
	 *   context (array)           – Platzhalterwerte für die Textvarianten
	 *   title, message (string)   – Ersatztext (Sprache der Erzeugung), wird gespeichert
	 *   link_text, link_url       – optionaler Link
	 *   html (bool)               – message enthält HTML (keine Zeilenumbruch-Umwandlung)
	 * @return int News-ID oder 0, wenn unterdrückt.
	 */
	public static function publish(WebSoccer $websoccer, DbConnection $db, $item) {
		try {
			return self::doPublish($websoccer, $db, $item);
		} catch (Exception $e) {
			self::$_runStats['errors']++;
			self::logError('publish failed (' . (isset($item['event']) ? $item['event'] : '?') . '): ' . $e->getMessage() . "\n" . $e->getTraceAsString());
			return 0;
		}
	}

	private static function doPublish(WebSoccer $websoccer, DbConnection $db, $item) {
		$event = isset($item['event']) ? (string) $item['event'] : '';
		if (!strlen($event) || !isset($item['title']) || !strlen((string) $item['title'])) {
			return 0;
		}

		self::ensureSchema($websoccer, $db);
		$prefix = $websoccer->getConfig('db_prefix');
		$now = $websoccer->getNowAsTimestamp();

		$teamId = isset($item['team_id']) ? (int) $item['team_id'] : 0;
		$team2Id = isset($item['team2_id']) ? (int) $item['team2_id'] : 0;
		$matchId = isset($item['match_id']) ? (int) $item['match_id'] : 0;
		$context = (isset($item['context']) && is_array($item['context'])) ? $item['context'] : array();

		$team = self::loadTeam($websoccer, $db, $teamId);
		$team2 = self::loadTeam($websoccer, $db, $team2Id);
		$match = self::loadMatch($websoccer, $db, $matchId);

		$context = self::enrichContext($websoccer, $db, $context, $team, $team2, $match);

		$involvesUser = ($team && (int) $team['user_id'] > 0) || ($team2 && (int) $team2['user_id'] > 0)
			|| (isset($item['user_id']) && (int) $item['user_id'] > 0);
		$leagueId = 0;
		if ($match && (int) $match['liga_id'] > 0) {
			$leagueId = (int) $match['liga_id'];
		} else if ($team && (int) $team['liga_id'] > 0) {
			$leagueId = (int) $team['liga_id'];
		}

		if ($involvesUser) {
			$scope = self::SCOPE_USER;
		} else if ($leagueId > 0 && self::isUserLeague($websoccer, $db, $leagueId)) {
			$scope = self::SCOPE_LEAGUE;
		} else {
			$scope = self::SCOPE_WORLD;
		}

		$decision = self::decide($websoccer, $event, $scope, $involvesUser);
		if (!$decision['allowed']) {
			self::$_runStats['suppressed']++;
			self::logDebug($websoccer, 'suppressed ' . $event . ' team=' . $teamId . ' scope=' . $scope . ' reason=' . $decision['reason']);
			return 0;
		}

		$importance = self::getImportance($event) + ($involvesUser ? self::USER_BONUS : 0);
		$dedupeKey = self::buildDedupeKey($event, $matchId, $teamId, isset($item['user_id']) ? (int) $item['user_id'] : 0, $now);

		$contextJson = count($context) ? json_encode($context) : '';
		$newsColumns = array(
			'datum' => $now,
			'autor_id' => 1,
			'titel' => function_exists('mb_substr') ? mb_substr((string) $item['title'], 0, 100, 'UTF-8') : substr((string) $item['title'], 0, 100),
			'nachricht' => (string) $item['message'],
			'c_br' => (!empty($item['html'])) ? '0' : '1',
			'c_links' => (isset($item['link_url']) && strlen((string) $item['link_url'])) ? '1' : '0',
			'c_smilies' => '0',
			'status' => '1'
		);
		if (isset($item['link_url']) && strlen((string) $item['link_url'])) {
			$newsColumns['linktext1'] = isset($item['link_text']) ? (string) $item['link_text'] : '';
			$newsColumns['linkurl1'] = (string) $item['link_url'];
		}
		$metaColumns = array(
			'event_key' => $event,
			'source' => isset($item['source']) ? (string) $item['source'] : '',
			'scope' => $scope,
			'team_id' => $teamId,
			'team2_id' => $team2Id,
			'liga_id' => $leagueId,
			'match_id' => $matchId,
			'dedupe_key' => $dedupeKey,
			'importance' => $importance,
			'context_data' => $contextJson,
			'created_date' => $now
		);

		// eine News pro Spiel bzw. pro Verein und Tag: die wichtigste gewinnt
		$existing = self::isEnabled($websoccer) ? self::findByDedupeKey($websoccer, $db, $dedupeKey) : null;
		if ($existing) {
			if ($importance <= (int) $existing['importance']) {
				self::$_runStats['suppressed']++;
				self::logDebug($websoccer, 'suppressed ' . $event . ' (dedupe ' . $dedupeKey . ' kept ' . $existing['event_key'] . ')');
				return 0;
			}
			$newsId = (int) $existing['news_id'];
			$newsColumns['linktext1'] = isset($newsColumns['linktext1']) ? $newsColumns['linktext1'] : '';
			$newsColumns['linkurl1'] = isset($newsColumns['linkurl1']) ? $newsColumns['linkurl1'] : '';
			$db->queryUpdate($newsColumns, $prefix . '_news', 'id = %d', $newsId);
			$db->queryUpdate($metaColumns, $prefix . '_news_meta', 'news_id = %d', $newsId);
			self::unlinkFanPressureStories($websoccer, $db, $newsId);
			self::$_runStats['replaced']++;
			self::logDebug($websoccer, 'replaced ' . $existing['event_key'] . ' by ' . $event . ' news=' . $newsId);
			return $newsId;
		}

		$db->queryInsert($newsColumns, $prefix . '_news');
		$newsId = (int) $db->getLastInsertedId();
		if ($newsId < 1) {
			return 0;
		}
		$metaColumns['news_id'] = $newsId;
		$db->queryInsert($metaColumns, $prefix . '_news_meta');

		self::$_runStats['published']++;
		if (!$involvesUser) {
			self::$_runStats['cpu']++;
			if ($scope == self::SCOPE_WORLD) {
				self::$_runStats['world']++;
			}
		}
		return $newsId;
	}

	/**
	 * Entscheidungsregel (ohne DB, damit testbar).
	 * @return array('allowed' => bool, 'reason' => string)
	 */
	public static function decide(WebSoccer $websoccer, $event, $scope, $involvesUser) {
		if (!self::isEnabled($websoccer)) {
			return array('allowed' => TRUE, 'reason' => 'newsfeed disabled');
		}
		if ($involvesUser) {
			return array('allowed' => TRUE, 'reason' => 'user');
		}
		if (!in_array($event, self::$_cpuWhitelist)) {
			return array('allowed' => FALSE, 'reason' => 'cpu event not whitelisted');
		}
		$cpuMax = self::getIntConfig($websoccer, 'newsfeed_cpu_max_per_run', self::DEFAULT_CPU_MAX_PER_RUN, 0);
		if (self::$_runStats['cpu'] >= $cpuMax) {
			return array('allowed' => FALSE, 'reason' => 'cpu limit');
		}
		if ($scope == self::SCOPE_WORLD) {
			$worldMax = self::getIntConfig($websoccer, 'newsfeed_world_max_per_run', self::DEFAULT_WORLD_MAX_PER_RUN, 0);
			if (self::$_runStats['world'] >= $worldMax) {
				return array('allowed' => FALSE, 'reason' => 'world limit');
			}
		}
		return array('allowed' => TRUE, 'reason' => 'cpu ok');
	}

	/**
	 * Eine News pro Spiel. Ohne Spielbezug: eine News pro Verein (bzw. User), Ereignis und Tag.
	 */
	public static function buildDedupeKey($event, $matchId, $teamId, $userId, $timestamp) {
		if ((int) $matchId > 0) {
			return 'm' . (int) $matchId;
		}
		$owner = ((int) $teamId > 0) ? ('t' . (int) $teamId) : ('u' . (int) $userId);
		return substr($owner . '_' . $event . '_' . date('Ymd', $timestamp), 0, 64);
	}

	public static function getImportance($event) {
		return isset(self::$_importance[$event]) ? self::$_importance[$event] : 20;
	}

	public static function getRunStats() {
		return self::$_runStats;
	}

	/** Nur für Tests. */
	public static function resetRunStats() {
		foreach (self::$_runStats as $key => $value) {
			self::$_runStats[$key] = 0;
		}
		self::$_userLeagues = null;
	}

	/**
	 * Wandelt einen FanPressure-Ereignisschlüssel in den NewsFeed-Ereignisnamen.
	 */
	public static function eventFromFanPressureKey($reasonKey) {
		return str_replace('fanpressure_reason_', '', (string) $reasonKey);
	}

	/* =====================================================
	 * Anzeige
	 * ===================================================== */

	/**
	 * Spalten und JOIN für News-Abfragen (NewsTab = Alias der News-Tabelle).
	 */
	public static function getMetaJoin(WebSoccer $websoccer) {
		return ' LEFT JOIN ' . $websoccer->getConfig('db_prefix') . '_news_meta AS NewsMetaTab ON NewsMetaTab.news_id = NewsTab.id';
	}

	public static function getMetaColumns() {
		return 'NewsMetaTab.event_key AS nf_event_key, NewsMetaTab.context_data AS nf_context_data, NewsMetaTab.team_id AS nf_team_id, NewsMetaTab.team2_id AS nf_team2_id, NewsMetaTab.liga_id AS nf_liga_id, NewsMetaTab.scope AS nf_scope';
	}

	/**
	 * Liefert Titel und Text in der aktuellen Sprache, oder NULL, wenn die News keine
	 * NewsFeed-Varianten hat (dann gilt die bisherige Darstellung).
	 *
	 * @return array|null array('title', 'message', 'team_id')
	 */
	public static function buildDisplay(WebSoccer $websoccer, I18n $i18n, $row) {
		if (!isset($row['nf_event_key']) || !strlen((string) $row['nf_event_key'])) {
			return null;
		}
		self::ensureMessagesLoaded($i18n);

		$context = array();
		if (isset($row['nf_context_data']) && strlen((string) $row['nf_context_data'])) {
			$decoded = json_decode($row['nf_context_data'], TRUE);
			if (is_array($decoded)) {
				$context = $decoded;
			}
		}
		$context = self::translateContext($i18n, $context);

		$rendered = self::renderVariant($i18n, (string) $row['nf_event_key'], $context, (int) $row['id']);
		if (!$rendered) {
			return null;
		}
		$rendered['team_id'] = isset($row['nf_team_id']) ? (int) $row['nf_team_id'] : 0;
		return $rendered;
	}

	/**
	 * Wählt eine Variante passend zur News-ID. Varianten mit Platzhaltern, für die kein
	 * Wert vorliegt, werden übersprungen.
	 *
	 * @return array|null array('title', 'message')
	 */
	public static function renderVariant(I18n $i18n, $event, $context, $seed) {
		$candidates = array();
		for ($i = 1; $i <= self::MAX_VARIANTS; $i++) {
			$titleKey = 'newsfeed_' . $event . '_title_' . $i;
			$messageKey = 'newsfeed_' . $event . '_message_' . $i;
			if (!$i18n->hasMessage($titleKey) || !$i18n->hasMessage($messageKey)) {
				continue;
			}
			$title = self::fillPlaceholders($i18n->getMessage($titleKey), $context);
			$message = self::fillPlaceholders($i18n->getMessage($messageKey), $context);
			if (self::hasOpenPlaceholder($title) || self::hasOpenPlaceholder($message)) {
				continue;
			}
			$candidates[] = array('title' => $title, 'message' => $message);
		}
		if (!count($candidates)) {
			return null;
		}
		return $candidates[abs((int) $seed) % count($candidates)];
	}

	public static function fillPlaceholders($text, $values) {
		foreach ($values as $key => $value) {
			if (is_array($value) || is_object($value) || $value === null) {
				continue;
			}
			$text = str_replace('{' . $key . '}', htmlspecialchars((string) $value, ENT_COMPAT, 'UTF-8'), $text);
		}
		return $text;
	}

	private static function hasOpenPlaceholder($text) {
		return (bool) preg_match('/\{[a-z0-9_]+\}/', $text);
	}

	/** Übersetzt sprachabhängige Kontextwerte (z. B. Spezialfähigkeit) erst beim Anzeigen. */
	private static function translateContext(I18n $i18n, $context) {
		if (isset($context['trait_label_key']) && strlen((string) $context['trait_label_key']) && $i18n->hasMessage($context['trait_label_key'])) {
			$context['trait'] = $i18n->getMessage($context['trait_label_key']);
		}
		return $context;
	}

	/**
	 * Lädt die Sprachdatei des Moduls newsfeed, falls der Nachrichten-Cache sie noch nicht
	 * enthält (z. B. vor dem Neuaufbau des Caches nach dem Hochladen).
	 */
	public static function ensureMessagesLoaded(I18n $i18n) {
		global $msg;
		$language = $i18n->getCurrentLanguage();
		if (isset(self::$_messagesLoaded[$language])) {
			return;
		}
		self::$_messagesLoaded[$language] = TRUE;

		if ($i18n->hasMessage('newsfeed_loaded_marker')) {
			return;
		}
		if (!isset($msg) || !is_array($msg)) {
			$msg = array();
		}
		$folder = defined('FOLDER_MODULES') ? FOLDER_MODULES : (dirname(__FILE__) . '/../../modules');
		$file = $folder . '/newsfeed/messages_' . $language . '.xml';
		if (!file_exists($file)) {
			$file = $folder . '/newsfeed/messages_de.xml';
		}
		if (!file_exists($file)) {
			return;
		}
		$xml = @simplexml_load_file($file);
		if (!$xml) {
			self::logError('could not parse ' . $file);
			return;
		}
		foreach ($xml->message as $node) {
			$id = (string) $node['id'];
			if (strlen($id) && !isset($msg[$id])) {
				$msg[$id] = (string) $node;
			}
		}
	}

	/* =====================================================
	 * Filter der Newsseite
	 * ===================================================== */

	public static function getFilterOptions() {
		return array('all', 'club', 'league', 'world');
	}

	/**
	 * Zusätzliche WHERE-Bedingung (ohne führendes AND) für den gewählten Filter.
	 * Alte News ohne Zusatzdaten erscheinen nur unter "Alle".
	 */
	public static function getFilterCondition($filter, $clubId, $leagueId) {
		$clubId = (int) $clubId;
		$leagueId = (int) $leagueId;
		if ($filter == 'club' && $clubId > 0) {
			return '(NewsMetaTab.team_id = ' . $clubId . ' OR NewsMetaTab.team2_id = ' . $clubId . ')';
		}
		if ($filter == 'league' && $leagueId > 0) {
			return 'NewsMetaTab.liga_id = ' . $leagueId;
		}
		if ($filter == 'world') {
			if ($leagueId > 0) {
				return '(NewsMetaTab.news_id IS NOT NULL AND NewsMetaTab.liga_id <> ' . $leagueId . ')';
			}
			return 'NewsMetaTab.news_id IS NOT NULL';
		}
		return '';
	}

	/* =====================================================
	 * Aufräumen
	 * ===================================================== */

	public static function applyRetention(WebSoccer $websoccer, DbConnection $db) {
		try {
			self::ensureSchema($websoccer, $db);
			$prefix = $websoccer->getConfig('db_prefix');
			$now = $websoccer->getNowAsTimestamp();
			$leagueDays = self::getIntConfig($websoccer, 'newsfeed_league_retention_days', self::DEFAULT_LEAGUE_RETENTION_DAYS, 1);
			$worldDays = self::getIntConfig($websoccer, 'newsfeed_world_retention_days', self::DEFAULT_WORLD_RETENTION_DAYS, 1);
			$leagueLimit = $now - $leagueDays * 86400;
			$worldLimit = $now - $worldDays * 86400;

			// Welt-News
			$db->executeQuery('DELETE N FROM ' . $prefix . '_news AS N INNER JOIN ' . $prefix . '_news_meta AS M ON M.news_id = N.id'
				. ' WHERE M.scope = \'world\' AND N.datum < ' . (int) $worldLimit);
			// User- und Liga-News sowie alte News ohne Zusatzdaten
			$db->executeQuery('DELETE N FROM ' . $prefix . '_news AS N LEFT JOIN ' . $prefix . '_news_meta AS M ON M.news_id = N.id'
				. ' WHERE (M.news_id IS NULL OR M.scope <> \'world\') AND N.datum < ' . (int) $leagueLimit);
			// Sicherheitsgrenze gegen unbegrenztes Wachstum
			$db->executeQuery('DELETE FROM ' . $prefix . '_news WHERE id NOT IN (SELECT id FROM (SELECT id FROM ' . $prefix . '_news ORDER BY datum DESC, id DESC LIMIT ' . self::HARD_CAP . ') AS Keep)');
			// verwaiste Zusatzdaten
			$db->executeQuery('DELETE M FROM ' . $prefix . '_news_meta AS M LEFT JOIN ' . $prefix . '_news AS N ON N.id = M.news_id WHERE N.id IS NULL');
		} catch (Exception $e) {
			self::logError('retention failed: ' . $e->getMessage());
		}
	}

	/**
	 * Schreibt die Zusammenfassung des Laufs ins Log (nur bei newsfeed_debug = 1).
	 */
	public static function logRunSummary(WebSoccer $websoccer) {
		$stats = self::$_runStats;
		if ($stats['published'] + $stats['replaced'] + $stats['suppressed'] + $stats['errors'] == 0) {
			return;
		}
		if ($stats['errors'] > 0) {
			self::log('WARNING', 'run summary: published=' . $stats['published'] . ' replaced=' . $stats['replaced'] . ' suppressed=' . $stats['suppressed'] . ' cpu=' . $stats['cpu'] . ' world=' . $stats['world'] . ' errors=' . $stats['errors']);
			return;
		}
		self::logDebug($websoccer, 'run summary: published=' . $stats['published'] . ' replaced=' . $stats['replaced'] . ' suppressed=' . $stats['suppressed'] . ' cpu=' . $stats['cpu'] . ' world=' . $stats['world']);
	}

	/* =====================================================
	 * Hilfsfunktionen
	 * ===================================================== */

	private static function loadTeam(WebSoccer $websoccer, DbConnection $db, $teamId) {
		if ((int) $teamId < 1) {
			return null;
		}
		$result = $db->querySelect('id, name, liga_id, user_id, platz', $websoccer->getConfig('db_prefix') . '_verein', 'id = %d', (int) $teamId, 1);
		$row = $result->fetch_array();
		$result->free();
		return $row ? $row : null;
	}

	private static function loadMatch(WebSoccer $websoccer, DbConnection $db, $matchId) {
		if ((int) $matchId < 1) {
			return null;
		}
		$result = $db->querySelect('id, spieltyp, liga_id, spieltag, home_verein, gast_verein, home_tore, gast_tore, pokalname', $websoccer->getConfig('db_prefix') . '_spiel', 'id = %d', (int) $matchId, 1);
		$row = $result->fetch_array();
		$result->free();
		return $row ? $row : null;
	}

	/**
	 * Ergänzt Platzhalterwerte, die die Quelle nicht mitliefert (Gegner, Tabellenplatz,
	 * Tore/Vorlagen eines Spielers, Schlüssel der Spezialfähigkeit).
	 */
	private static function enrichContext(WebSoccer $websoccer, DbConnection $db, $context, $team, $team2, $match) {
		if ($team && !isset($context['team'])) {
			$context['team'] = $team['name'];
		}
		if ($team2 && !isset($context['team2'])) {
			$context['team2'] = $team2['name'];
		}

		if ($match && $team) {
			$isHome = ((int) $match['home_verein'] == (int) $team['id']);
			$opponentId = $isHome ? (int) $match['gast_verein'] : (int) $match['home_verein'];
			if (!isset($context['opponent']) && $opponentId > 0) {
				$opponent = ($team2 && (int) $team2['id'] == $opponentId) ? $team2 : self::loadTeam($websoccer, $db, $opponentId);
				if ($opponent) {
					$context['opponent'] = $opponent['name'];
				}
			}
			if ($match['spieltyp'] == 'Ligaspiel') {
				if (!isset($context['place']) && (int) $team['platz'] > 0) {
					$context['place'] = (int) $team['platz'];
				}
				if (!isset($context['matchday']) && (int) $match['spieltag'] > 0) {
					$context['matchday'] = (int) $match['spieltag'];
				}
			} else if ($match['spieltyp'] == 'Pokalspiel' && !isset($context['cup']) && strlen((string) $match['pokalname'])) {
				$context['cup'] = $match['pokalname'];
			}
		}

		if ($match && isset($context['player_id']) && (int) $context['player_id'] > 0 && !isset($context['goals'])) {
			$result = $db->querySelect('tore, assists', $websoccer->getConfig('db_prefix') . '_spiel_berechnung', 'spiel_id = %d AND spieler_id = %d', array((int) $match['id'], (int) $context['player_id']), 1);
			$row = $result->fetch_array();
			$result->free();
			if ($row) {
				$context['goals'] = (int) $row['tore'];
				$context['assists'] = (int) $row['assists'];
			}
		}

		if (isset($context['trait_key']) && !isset($context['trait_label_key']) && class_exists('PlayerTraitsDataService')) {
			$labelKey = PlayerTraitsDataService::getTraitLabelKey($context['trait_key']);
			if (strlen((string) $labelKey)) {
				$context['trait_label_key'] = $labelKey;
			}
		}

		// Werte, die nur Ballast sind oder sprachabhängig vorformuliert wurden
		unset($context['reason']);
		return $context;
	}

	private static function isUserLeague(WebSoccer $websoccer, DbConnection $db, $leagueId) {
		if (self::$_userLeagues === null) {
			self::$_userLeagues = array();
			$result = $db->querySelect('DISTINCT liga_id', $websoccer->getConfig('db_prefix') . '_verein', 'user_id > 0 AND liga_id IS NOT NULL');
			while ($row = $result->fetch_array()) {
				self::$_userLeagues[(int) $row['liga_id']] = TRUE;
			}
			$result->free();
		}
		return isset(self::$_userLeagues[(int) $leagueId]);
	}

	private static function findByDedupeKey(WebSoccer $websoccer, DbConnection $db, $dedupeKey) {
		$result = $db->querySelect('news_id, event_key, importance', $websoccer->getConfig('db_prefix') . '_news_meta', 'dedupe_key = \'%s\' ORDER BY importance DESC', $dedupeKey, 1);
		$row = $result->fetch_array();
		$result->free();
		return $row ? $row : null;
	}

	/** Beim Ersetzen darf keine alte FanPressure-Story mehr auf die News zeigen. */
	private static function unlinkFanPressureStories(WebSoccer $websoccer, DbConnection $db, $newsId) {
		try {
			$db->queryUpdate(array('news_id' => 0), $websoccer->getConfig('db_prefix') . '_fanpressure_story_log', 'news_id = %d', (int) $newsId);
		} catch (Exception $e) {
			// Tabelle existiert nicht (FanPressure nicht installiert) – nichts zu tun
		}
	}

	private static function log($level, $message) {
		error_log(date('Y-m-d H:i:s') . ' | ' . $level . ' | ' . self::COMPONENT . ' | ' . $message);
	}

	private static function logError($message) {
		self::log('ERROR', $message);
	}

	private static function logDebug(WebSoccer $websoccer, $message) {
		if (self::getBooleanConfig($websoccer, 'newsfeed_debug', FALSE)) {
			self::log('DEBUG', $message);
		}
	}
}
?>
