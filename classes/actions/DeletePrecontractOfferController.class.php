<?php
/******************************************************

  This file is part of OpenWebSoccer-Sim.

  OpenWebSoccer-Sim is free software: you can redistribute it and/or modify it under
  the terms of the GNU Lesser General Public License as published by the Free
  Software Foundation, either version 3 of the License, or any later version.

  OpenWebSoccer-Sim is distributed in the hope that it will be
  useful, but WITHOUT ANY WARRANTY; without even the implied
  warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the GNU
  Lesser General Public License for more details.

  You should have received a copy of the GNU Lesser General Public
  License along with OpenWebSoccer-Sim.  If not, see <http://www.gnu.org/licenses/>.

******************************************************/

/**
 * Deletes a finished pre-contract offer entry (rejected, cancelled or completed)
 * from the own club's history on the transfermarket page.
 * Open and accepted offers cannot be deleted because game logic depends on them.
 *
 * @author Ingo Hofmann
 */
class DeletePrecontractOfferController implements IActionController {
	private $_i18n;
	private $_websoccer;
	private $_db;

	public function __construct(I18n $i18n, WebSoccer $websoccer, DbConnection $db) {
		$this->_i18n = $i18n;
		$this->_websoccer = $websoccer;
		$this->_db = $db;
	}

	/**
	 * (non-PHPdoc)
	 * @see IActionController::executeAction()
	 */
	public function executeAction($parameters) {
		// check if feature is enabled
		if (!$this->_websoccer->getConfig("transfermarket_enabled")) {
			return NULL;
		}

		$clubId = $this->_websoccer->getUser()->getClubId($this->_websoccer, $this->_db);
		if ($clubId < 1) {
			throw new Exception($this->_i18n->getMessage("feature_requires_team"));
		}

		// get the pre-contract offer and check ownership
		$result = $this->_db->querySelect("*", $this->_websoccer->getConfig("db_prefix") . "_player_precontract",
				"id = %d AND destination_team_id = %d", array($parameters["id"], $clubId));
		$offer = $result->fetch_array();
		$result->free();

		if (!$offer) {
			throw new Exception($this->_i18n->getMessage("precontract_delete_notfound"));
		}

		// only finished offers may be deleted; open/accepted offers are still game-relevant
		if (!in_array($offer["status"], PlayerPrecontractDataService::getDeletableStatuses())) {
			throw new Exception($this->_i18n->getMessage("precontract_delete_not_allowed"));
		}

		$this->_db->queryDelete($this->_websoccer->getConfig("db_prefix") . "_player_precontract",
				"id = %d AND destination_team_id = %d", array($parameters["id"], $clubId));

		$this->_websoccer->addFrontMessage(new FrontMessage(MESSAGE_TYPE_SUCCESS,
				$this->_i18n->getMessage("precontract_delete_success"), ""));

		return "transfermarket";
	}

}

?>
