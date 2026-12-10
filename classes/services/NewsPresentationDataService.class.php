<?php
/******************************************************

  This file is part of OpenWebSoccer-Sim.

  OpenWebSoccer-Sim is free software: you can redistribute it
  and/or modify it under the terms of the
  GNU Lesser General Public License
  as published by the Free Software Foundation, either version 3 of
  the License, or any later version.

******************************************************/

/**
 * Presentation helpers for the news pages:
 * - detects clubs (with uploaded logo) mentioned in a news article
 * - assigns a visual category (icon/color) to an article
 */
class NewsPresentationDataService {

	const MIN_CLUB_NAME_LENGTH = 4;

	private static $_clubIndex = null;

	/**
	 * All clubs that have an uploaded logo, longest names first (so "Hertha BSC II" wins over "Hertha BSC").
	 *
	 * @return array list of array('id', 'name', 'picture')
	 */
	public static function getClubLogoIndex(WebSoccer $websoccer, DbConnection $db) {
		if (self::$_clubIndex !== null) {
			return self::$_clubIndex;
		}

		self::$_clubIndex = array();
		try {
			$result = $db->querySelect('id, name, bild', $websoccer->getConfig('db_prefix') . '_verein',
				'bild IS NOT NULL AND bild != \'\' AND name IS NOT NULL AND CHAR_LENGTH(name) >= %d', self::MIN_CLUB_NAME_LENGTH);
			while ($row = $result->fetch_array()) {
				self::$_clubIndex[] = array('id' => (int) $row['id'], 'name' => trim((string) $row['name']), 'picture' => $row['bild']);
			}
			$result->free();

			usort(self::$_clubIndex, function($a, $b) {
				return strlen($b['name']) - strlen($a['name']);
			});
		} catch (Exception $e) {
			error_log(date('Y-m-d H:i:s') . ' | ERROR | NewsPresentationDataService | club logo index failed: ' . $e->getMessage());
			self::$_clubIndex = array();
		}

		return self::$_clubIndex;
	}

	/**
	 * Finds clubs (with logo) that are mentioned in title or message.
	 *
	 * @param array $preferredClub optional club directly linked to the article (id, name, picture).
	 * @return array list of array('id', 'name', 'picture')
	 */
	public static function detectClubs(WebSoccer $websoccer, DbConnection $db, $title, $message, $preferredClub = null, $max = 2) {
		$clubs = array();
		$usedIds = array();

		if (is_array($preferredClub) && !empty($preferredClub['id']) && strlen((string) $preferredClub['picture'])) {
			$clubs[] = array('id' => (int) $preferredClub['id'], 'name' => $preferredClub['name'], 'picture' => $preferredClub['picture']);
			$usedIds[(int) $preferredClub['id']] = TRUE;
		}

		$text = ' ' . html_entity_decode(strip_tags((string) $title . ' ' . (string) $message), ENT_QUOTES, 'UTF-8') . ' ';
		if (count($clubs) >= $max || strlen(trim($text)) === 0) {
			return $clubs;
		}

		$found = array();
		foreach (self::getClubLogoIndex($websoccer, $db) as $club) {
			$name = $club['name'];
			$pos = strpos($text, $name);
			if ($pos === FALSE) {
				continue;
			}
			$pattern = '/(?<![\p{L}\p{N}])' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/u';
			if (!@preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE)) {
				continue;
			}

			// blank out all occurrences so that shorter names inside them are not matched again
			$offset = $match[0][1];
			$blanked = @preg_replace($pattern, str_repeat(' ', strlen($name)), $text);
			if ($blanked !== NULL) {
				$text = $blanked;
			}

			if (!isset($usedIds[$club['id']])) {
				$found[$offset] = $club;
				$usedIds[$club['id']] = TRUE;
			}
		}

		// order of appearance in text
		ksort($found);
		foreach ($found as $club) {
			if (count($clubs) >= $max) {
				break;
			}
			$clubs[] = $club;
		}

		return $clubs;
	}

	/**
	 * Visual category of an article.
	 *
	 * @return array('key', 'icon')
	 */
	public static function detectCategory($eventKey, $title, $message) {
		$eventKey = (string) $eventKey;
		$text = strip_tags((string) $title . ' ' . (string) $message);

		if (strlen($eventKey)) {
			if (strpos($eventKey, 'derby') !== FALSE) {
				return self::_category('derby');
			}
			if (preg_match('/loss|elimination|failed|penalty|prices_high/', $eventKey)) {
				return self::_category('crisis');
			}
			if (strpos($eventKey, 'transfer') !== FALSE) {
				return self::_category('transfer');
			}
			if (strpos($eventKey, 'trait') !== FALSE) {
				return self::_category('player');
			}
			if (preg_match('/win|upset|completed/', $eventKey)) {
				return self::_category('victory');
			}
			if (preg_match('/mood|prices_low|youth/', $eventKey)) {
				return self::_category('fans');
			}
		}

		$title = (string) $title;
		if (preg_match('/Derby/u', $text)) {
			return self::_category('derby');
		}
		if (preg_match('/Krise|Druck|Niederlage|Unruhe|Pleite|Pokal-Aus|verfehlt|Abstieg/u', $title)) {
			return self::_category('crisis');
		}
		if (preg_match('/Euphorie|begeistert|Fans/u', $title)) {
			return self::_category('fans');
		}
		if (preg_match('/prägt das Spiel|Spezialfähigkeit|Torjäger|Hattrick/u', $text)) {
			return self::_category('player');
		}
		if (preg_match('/Transfer|Wechsel|wechselt|verpflichtet|Neuzugang|Leihe/u', $text)) {
			return self::_category('transfer');
		}
		if (preg_match('/Auszeichnung|Abzeichen|Award/u', $text)) {
			return self::_category('award');
		}
		if (preg_match('/Partnerschaft|Kooperation/u', $text)) {
			return self::_category('club');
		}
		if (preg_match('/Ausrufezeichen|Sieg|Siege|Triumph|Meister|Aufstieg|Überraschung/u', $title)) {
			return self::_category('victory');
		}

		return self::_category('general');
	}

	/**
	 * Plain text teaser (HTML stripped, never cuts in the middle of a tag).
	 */
	public static function createTeaser($message, $maxLength) {
		$text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(array('<br>', '<br/>', '<br />'), ' ', (string) $message)), ENT_QUOTES, 'UTF-8')));
		if (strlen($text) > $maxLength) {
			$text = wordwrap($text, $maxLength);
			$text = substr($text, 0, strpos($text, "\n")) . '…';
		}
		return $text;
	}

	private static function _category($key) {
		$icons = array(
			'derby' => 'icon-fire',
			'crisis' => 'icon-warning-sign',
			'fans' => 'icon-heart',
			'player' => 'icon-star',
			'transfer' => 'icon-exchange',
			'award' => 'icon-certificate',
			'club' => 'icon-link',
			'victory' => 'icon-trophy',
			'general' => 'icon-bullhorn'
		);
		return array('key' => $key, 'icon' => $icons[$key]);
	}
}
?>
