<?php
/******************************************************

  This file is part of OpenWebSoccer-Sim.

  OpenWebSoccer-Sim is free software: you can redistribute it 
  and/or modify it under the terms of the 
  GNU Lesser General Public License 
  as published by the Free Software Foundation, either version 3 of
  the License, or any later version.

  OpenWebSoccer-Sim is distributed in the hope that it will be
  useful, but WITHOUT ANY WARRANTY; without even the implied
  warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. 
  See the GNU Lesser General Public License for more details.

  You should have received a copy of the GNU Lesser General Public 
  License along with OpenWebSoccer-Sim.  
  If not, see <http://www.gnu.org/licenses/>.

******************************************************/
define("NEWS_ENTRIES_PER_PAGE", 12);
define("NEWS_TEASER_MAXLENGTH", 256);

/**
 * @author Ingo Hofmann
 */
class NewsListModel implements IModel {
	private $_db;
	private $_i18n;
	private $_websoccer;
	
	public function __construct($db, $i18n, $websoccer) {
		$this->_db = $db;
		$this->_i18n = $i18n;
		$this->_websoccer = $websoccer;
	}
	
	/**
	 * (non-PHPdoc)
	 * @see IModel::renderView()
	 */
	public function renderView() {
		return TRUE;
	}
	
	/**
	 * (non-PHPdoc)
	 * @see IModel::getTemplateParameters()
	 */
	public function getTemplateParameters() {
		NewsDataService::trimToMaximum($this->_websoccer, $this->_db);
		$prefix = $this->_websoccer->getConfig("db_prefix");

		// CM23 NewsFeed: Filter Mein Verein / Meine Liga / Welt / Alle
		$newsFeed = class_exists("NewsFeedDataService");
		$scopeFilter = "all";
		$scopeFilters = array();
		$scopeCondition = "";
		$metaJoin = "";
		$metaColumns = "";
		if ($newsFeed) {
			NewsFeedDataService::ensureSchema($this->_websoccer, $this->_db);
			NewsFeedDataService::ensureMessagesLoaded($this->_i18n);
			$metaJoin = NewsFeedDataService::getMetaJoin($this->_websoccer);
			$metaColumns = ", " . NewsFeedDataService::getMetaColumns();

			$clubId = 0;
			$leagueId = 0;
			if ($this->_websoccer->getUser()->id > 0) {
				$clubId = (int) $this->_websoccer->getUser()->getClubId($this->_websoccer, $this->_db);
				if ($clubId > 0) {
					$clubResult = $this->_db->querySelect("liga_id", $prefix . "_verein", "id = %d", $clubId, 1);
					$clubRow = $clubResult->fetch_array();
					$clubResult->free();
					$leagueId = $clubRow ? (int) $clubRow["liga_id"] : 0;
				}
			}
			$scopeFilters[] = "all";
			if ($clubId > 0) {
				$scopeFilters[] = "club";
			}
			if ($leagueId > 0) {
				$scopeFilters[] = "league";
			}
			$scopeFilters[] = "world";

			$requested = (string) $this->_websoccer->getRequestParameter("filter");
			if (in_array($requested, $scopeFilters)) {
				$scopeFilter = $requested;
			}
			$scopeCondition = NewsFeedDataService::getFilterCondition($scopeFilter, $clubId, $leagueId);
			if (count($scopeFilters) < 3) {
				$scopeFilters = array();
			}
		}
		$scopeWhere = strlen($scopeCondition) ? " AND " . $scopeCondition : "";

		$fromTable = $prefix . "_news AS NewsTab" . $metaJoin;
		$whereCondition = "NewsTab.status = %d" . $scopeWhere;
		$parameters = "1";

		// count items for pagination
		$result = $this->_db->querySelect("COUNT(*) AS hits", $fromTable, $whereCondition, $parameters);
		$rows = $result->fetch_array();
		$result->free();

		// enable paginations
		$eps = NEWS_ENTRIES_PER_PAGE;
		$paginator = new Paginator($rows["hits"], $eps, $this->_websoccer);
		if ($scopeFilter != "all") {
			$paginator->addParameter("filter", $scopeFilter);
		}

		// select
		$fromTable = $prefix . "_news AS NewsTab" . $metaJoin . " LEFT JOIN " . $prefix . "_fanpressure_story_log AS FanStoryTab ON FanStoryTab.news_id = NewsTab.id LEFT JOIN " . $prefix . "_verein AS TeamTab ON TeamTab.id = IF(FanStoryTab.team_id IS NOT NULL, FanStoryTab.team_id, " . ($newsFeed ? "NewsMetaTab.team_id" : "NULL") . ")";
		$columns = "NewsTab.id, NewsTab.titel, NewsTab.datum, NewsTab.nachricht, FanStoryTab.team_id, FanStoryTab.user_id, FanStoryTab.event_key, FanStoryTab.context_data, FanStoryTab.mood_change, FanStoryTab.pressure_change, FanStoryTab.board_change, FanStoryTab.chemistry_change, TeamTab.name AS team_name, TeamTab.bild AS team_picture" . $metaColumns;
		$whereCondition = "NewsTab.status = %d" . $scopeWhere . " ORDER BY NewsTab.datum DESC, NewsTab.id DESC";
		$limit = $paginator->getFirstIndex() .",". $eps;
		$result = $this->_db->querySelect($columns, $fromTable, $whereCondition, $parameters, $limit);
		
		$articles = array();
		while ($article = $result->fetch_array()) {
			$display = $this->_getDisplayArticle($article);
			$preferredClub = array(
				"id" => isset($article["team_id"]) ? (int) $article["team_id"] : 0,
				"name" => isset($article["team_name"]) ? $article["team_name"] : "",
				"picture" => isset($article["team_picture"]) ? $article["team_picture"] : ""
			);
			$categoryKey = (isset($article["event_key"]) && strlen((string) $article["event_key"])) ? $article["event_key"] : (isset($article["nf_event_key"]) ? (string) $article["nf_event_key"] : "");
			$category = NewsPresentationDataService::detectCategory($categoryKey, $display["title"], $display["message"]);
			$isFirstPage = ($paginator->getFirstIndex() == 0);
			$index = count($articles);
			$articles[] = array("id" => $article["id"],
								"title" => $display["title"],
								"date" => $this->_websoccer->getFormattedDate($article["datum"]),
								"timestamp" => (int) $article["datum"],
								"teaser" => NewsPresentationDataService::createTeaser($display["message"], NEWS_TEASER_MAXLENGTH),
								"category" => $category["key"],
								"category_icon" => $category["icon"],
								"clubs" => NewsPresentationDataService::detectClubs($this->_websoccer, $this->_db, $display["title"], $display["message"], $preferredClub, 2),
                                "tile_size" => ($index === 0 && $isFirstPage) ? "large" : ($index < 3 ? "medium" : "small"));
		}
		$result->free();
		
		$categories = array();
		foreach ($articles as $item) {
			if (!isset($categories[$item["category"]])) {
				$categories[$item["category"]] = array("key" => $item["category"], "icon" => $item["category_icon"], "count" => 0);
			}
			$categories[$item["category"]]["count"]++;
		}

		return array("articles" => $articles, "paginator" => $paginator, "categories" => array_values($categories),
			"scope_filters" => $scopeFilters, "scope_filter" => $scopeFilter);
	}


	private function _getDisplayArticle($article) {
		$title = $article["titel"];
		$message = $article["nachricht"];

		// CM23 NewsFeed: Text in der Sprache des Lesers aus den Varianten
		if (class_exists("NewsFeedDataService")) {
			$feedDisplay = NewsFeedDataService::buildDisplay($this->_websoccer, $this->_i18n, $article);
			if ($feedDisplay) {
				return array("title" => $feedDisplay["title"], "message" => $feedDisplay["message"]);
			}
		}

		if (isset($article["event_key"]) && strlen((string) $article["event_key"]) && class_exists("FanPressureDataService")) {
			$storyRow = array(
				"team_id" => isset($article["team_id"]) ? $article["team_id"] : 0,
				"user_id" => isset($article["user_id"]) ? $article["user_id"] : 0,
				"event_key" => $article["event_key"],
				"title" => $article["titel"],
				"message" => $article["nachricht"],
				"context_data" => isset($article["context_data"]) ? $article["context_data"] : "",
				"mood_change" => isset($article["mood_change"]) ? $article["mood_change"] : 0,
				"pressure_change" => isset($article["pressure_change"]) ? $article["pressure_change"] : 0,
				"board_change" => isset($article["board_change"]) ? $article["board_change"] : 0,
				"chemistry_change" => isset($article["chemistry_change"]) ? $article["chemistry_change"] : 0,
				"team_name" => isset($article["team_name"]) ? $article["team_name"] : ""
			);
			$storyRow = FanPressureDataService::normalizeStoryDisplayRow($this->_websoccer, $this->_i18n, $storyRow);
			$title = $storyRow["title"];
			$message = $storyRow["message"];
		}

		return array("title" => $title, "message" => $message);
	}

	private function _shortenMessage($message) {
		if (strlen($message) > NEWS_TEASER_MAXLENGTH) {
			$message = wordwrap($message, NEWS_TEASER_MAXLENGTH);
			$message = substr($message, 0, strpos($message, "\n")) . "...";
		}
		return $message;
	}
	
}

?>