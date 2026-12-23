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
class TransfermarketOverviewModel implements IModel {
	private $_db;
	private $_i18n;
	private $_websoccer;

	public function __construct($db, $i18n, $websoccer) {
		$this->_db = $db;
		$this->_i18n = $i18n;
		$this->_websoccer = $websoccer;
	}

	public function renderView() {
		return ($this->_websoccer->getConfig("transfermarket_enabled") == 1);
	}

	public function getTemplateParameters() {

		$teamId = $this->_websoccer->getUser()->getClubId($this->_websoccer, $this->_db);
		if ($teamId < 1) {
			throw new Exception($this->_i18n->getMessage("feature_requires_team"));
		}

		$positionInput = $this->_websoccer->getRequestParameter("position");
		$positionFilter = $positionInput;

		$filterDefinitions = PlayersDataService::getTransfermarketFilterDefinitions($this->_websoccer);
		$advancedFilters = array();
		$advancedFiltersActive = false;

		foreach ($filterDefinitions as $filterKey => $filterDefinition) {
			$minValue = $this->_getNumericRequestParameter($filterKey . "_min");
			$maxValue = $this->_getNumericRequestParameter($filterKey . "_max");

			if ($minValue !== null && $maxValue !== null && $minValue > $maxValue) {
				$tmpValue = $minValue;
				$minValue = $maxValue;
				$maxValue = $tmpValue;
			}

			$advancedFilters[$filterKey] = array(
				"min" => $minValue,
				"max" => $maxValue
			);

			if ($minValue !== null || $maxValue !== null) {
				$advancedFiltersActive = true;
			}
		}

		$count = PlayersDataService::countPlayersOnTransferList($this->_websoccer, $this->_db, $positionFilter, $advancedFilters);
		$countOffers = PlayersDataService::countPlayerOffers($this->_websoccer, $this->_db);

		$eps = $this->_websoccer->getConfig("entries_per_page");
		$paginator = new Paginator($count, $eps, $this->_websoccer);

		if ($positionFilter != null && strlen(trim($positionFilter)) > 0) {
		    $paginator->addParameter("position", $positionInput);
		}

		foreach ($advancedFilters as $filterKey => $values) {
			if ($values["min"] !== null) {
				$paginator->addParameter($filterKey . "_min", $values["min"]);
			}
			if ($values["max"] !== null) {
				$paginator->addParameter($filterKey . "_max", $values["max"]);
			}
		}

		if ($count > 0) {
			$players = PlayersDataService::getPlayersOnTransferList($this->_websoccer, $this->_db, $paginator->getFirstIndex(), $eps, $positionFilter, $advancedFilters);
		} else {
			$players = array();
		}

		$offers = TransfermarketDataService::getTransferOffers($this->_websoccer, $this->_db, $teamId);
		$bids = TransfermarketDataService::getCurrentBidsOfTeam($this->_websoccer, $this->_db, $teamId);
		$myplayers = TransfermarketDataService::getPlayersOnTLByTeamId($this->_websoccer, $this->_db, $teamId);
		$precontractStatusFilter = $this->_getPrecontractStatusFilter();
		$precontractOffers = $this->_getPrecontractOffers($teamId, $precontractStatusFilter);

		// Direct offers (cm23_transfer_offer), incl. partner club offers. These are a separate
		// system from transfer list bids (cm23_transfer_angebot) and were not shown here before.
		$directOffersReceived = array();
		$directOffersSent = array();
		if ($this->_websoccer->getConfig("transferoffers_enabled") == 1) {
			$directOffersReceived = DirectTransfersDataService::getReceivedOffers($this->_websoccer, $this->_db, 0, 200, $teamId);
			$directOffersSent = DirectTransfersDataService::getSentOffers($this->_websoccer, $this->_db, 0, 200, $teamId,
				$this->_websoccer->getUser()->id);
		}
		// rejected offers stay visible in the list, but are not open any more
		$directOffersSentOpen = 0;
		foreach ($directOffersSent as $directOffer) {
			if ((int) $directOffer["offer_rejected_date"] === 0) {
				$directOffersSentOpen++;
			}
		}

		$activeTab = $this->_websoccer->getRequestParameter("tab");
		if (!in_array($activeTab, array("market", "offers", "lasttransfers", "mytransfers"))) {
			$activeTab = "market";
		}
		$activeOffersTab = $this->_websoccer->getRequestParameter("offerstab");
		if (!in_array($activeOffersTab, array("received", "sent", "precontract", "listed"))) {
			$activeOffersTab = "received";
		}
		$forcedOffersTab = $this->_getForcedOffersTab();
		if ($forcedOffersTab !== null) {
			$activeTab = "offers";
			$activeOffersTab = $forcedOffersTab;
		}

		return array(
			"transferplayers" => $players,
			"playerscount" => $count,
			"playeroffers" => $countOffers,
			"paginator" => $paginator,
			"transfermarket_filter_definitions" => $filterDefinitions,
			"transfermarket_advancedfilters_active" => $advancedFiltersActive,
			"offers" => $offers,
			"bids" => $bids,
			"myplayers" => $myplayers,
			"precontractoffers" => $precontractOffers,
			"precontract_status_filter" => $precontractStatusFilter,
			"directoffers_received" => $directOffersReceived,
			"directoffers_sent" => $directOffersSent,
			"directoffers_sent_open" => $directOffersSentOpen,
			"active_tab" => $activeTab,
			"active_offers_tab" => $activeOffersTab
		);
	}

	/**
	 * After an offer action, or when a former offer page has been requested, the matching offers tab is opened.
	 */
	private function _getForcedOffersTab() {
		$tabsByAction = array(
			"accept_offer" => "received",
			"reject_offer" => "received",
			"directtransfer-accept" => "received",
			"directtransfer-reject" => "received",
			"directtransfer-cancel" => "sent",
			"withdraw-bid" => "sent",
			"withdraw-bid-id" => "sent",
			"remove-player-from-transfermarket" => "listed",
			"delete-precontract-offer" => "precontract"
		);
		$actionId = $this->_websoccer->getRequestParameter("action");
		if ($actionId !== null && isset($tabsByAction[$actionId])) {
			return $tabsByAction[$actionId];
		}

		return PageIdRouter::getOffersTabOfLegacyPage($this->_websoccer->getRequestParameter("page"));
	}

	/**
	 * Returns the whitelisted status filter for the pre-contract offers list or null for "all".
	 */
	private function _getPrecontractStatusFilter() {
		$statusFilter = $this->_websoccer->getRequestParameter("precontractstatus");
		if ($statusFilter !== null && in_array($statusFilter, PlayerPrecontractDataService::getAllStatuses())) {
			return $statusFilter;
		}

		return null;
	}

	private function _getPrecontractOffers($teamId, $statusFilter = null) {
		$columns = array();
		$columns['PC.id'] = 'id';
		$columns['PC.player_id'] = 'player_id';
		$columns['PC.current_team_id'] = 'current_team_id';
		$columns['PC.contract_salary'] = 'contract_salary';
		$columns['PC.contract_goal_bonus'] = 'contract_goal_bonus';
		$columns['PC.hand_money'] = 'hand_money';
		$columns['PC.contract_matches'] = 'contract_matches';
		$columns['PC.created_date'] = 'created_date';
		$columns['PC.decision_after_matches'] = 'decision_after_matches';
		$columns['PC.waited_matches'] = 'waited_matches';
		$columns['PC.decision_date'] = 'decision_date';
		$columns['PC.status'] = 'status';
		$columns['P.vorname'] = 'player_firstname';
		$columns['P.nachname'] = 'player_lastname';
		$columns['P.kunstname'] = 'player_pseudonym';
		$columns['P.position_main'] = 'position_main';
		$columns['P.position_second'] = 'position_second';
		$columns['C.name'] = 'current_team_name';

		$fromTable = $this->_websoccer->getConfig('db_prefix') . '_player_precontract AS PC';
		$fromTable .= ' INNER JOIN ' . $this->_websoccer->getConfig('db_prefix') . '_spieler AS P ON P.id = PC.player_id';
		$fromTable .= ' LEFT JOIN ' . $this->_websoccer->getConfig('db_prefix') . '_verein AS C ON C.id = PC.current_team_id';
		$whereCondition = 'PC.destination_team_id = %d';
		$whereParams = array($teamId);
		if ($statusFilter !== null) {
			$whereCondition .= " AND PC.status = '%s'";
			$whereParams[] = $statusFilter;
		}
		$whereCondition .= ' ORDER BY PC.created_date DESC, PC.id DESC';

		$offers = array();
		$result = $this->_db->querySelect($columns, $fromTable, $whereCondition, $whereParams);
		while ($offer = $result->fetch_array()) {
			$offers[] = $offer;
		}
		$result->free();

		return $offers;
	}

	private function _getNumericRequestParameter($parameterName) {
		$value = $this->_websoccer->getRequestParameter($parameterName);

		if ($value === null) {
			return null;
		}

		$value = trim($value);
		if ($value === '') {
			return null;
		}

		$value = str_replace(',', '.', $value);
		if (!is_numeric($value)) {
			return null;
		}

		return round((float) $value, 2);
	}

}

?>
