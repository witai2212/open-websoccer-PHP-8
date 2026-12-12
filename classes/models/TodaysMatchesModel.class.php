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

/**
 * @author Ingo Hofmann
 */
class TodaysMatchesModel implements IModel {
	private $_db;
	private $_i18n;
	private $_websoccer;
	private $_teamId;
	
	public function __construct($db, $i18n, $websoccer) {
		$this->_db = $db;
		$this->_i18n = $i18n;
		$this->_websoccer = $websoccer;
	}
	
	public function renderView() {
		return TRUE;
	}
	
	public function getTemplateParameters() {
		
		$matches = array();
		$paginator = null;
		
		// Task 1217: Filter (Liga / Kontinent / Pokale)
		$leagueId = max(0, (int) $this->_websoccer->getRequestParameter("leagueid"));
		$continentId = max(0, (int) $this->_websoccer->getRequestParameter("continent"));
		$cups = ((int) $this->_websoccer->getRequestParameter("cups") === 1);
		$filter = array("league_id" => $leagueId, "continent_id" => $continentId, "cups" => $cups);
		
		$count = MatchesDataService::countTodaysMatches($this->_websoccer, $this->_db, $filter);
		
		if ($count) {
			$eps = $this->_websoccer->getConfig("entries_per_page");
			$paginator = new Paginator($count, $eps, $this->_websoccer);
			if ($leagueId > 0) {
				$paginator->addParameter("leagueid", $leagueId);
			}
			if ($continentId > 0) {
				$paginator->addParameter("continent", $continentId);
			}
			if ($cups) {
				$paginator->addParameter("cups", 1);
			}
			
			$matches = MatchesDataService::getTodaysMatches($this->_websoccer, $this->_db, $paginator->getFirstIndex(), $eps, $filter);
		}
		
		return array("matches" => $matches, "paginator" => $paginator,
				"leagues" => LeagueDataService::getLeaguesSortedByCountry($this->_websoccer, $this->_db),
				"my_league_id" => LeagueDataService::getLeagueIdOfCurrentUserClub($this->_websoccer, $this->_db),
				"filter_league_id" => $leagueId,
				"filter_continent_id" => $continentId,
				"filter_cups" => $cups);
	}
	
	
}

?>