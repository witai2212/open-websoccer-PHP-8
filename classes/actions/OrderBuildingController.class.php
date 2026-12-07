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

// CM23 | 2026-09-06 | Revision 2 | Task 1020

/**
 * Validates and stores a building order for the stadium environment.
 */
class OrderBuildingController implements IActionController {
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

		$buildingId = (int) $parameters['id'];
		$user = $this->_websoccer->getUser();
		$teamId = $user->getClubId($this->_websoccer, $this->_db);
		if (!$teamId) {
			throw new Exception($this->_i18n->getMessage("feature_requires_team"));
		}

		$dbPrefix = $this->_websoccer->getConfig('db_prefix');
		$result = $this->_db->querySelect('*', $dbPrefix . '_stadiumbuilding', 'id = %d', $buildingId);
		$building = $result->fetch_array();
		$result->free();

		if (!$building) {
			throw new Exception('illegal building.');
		}

		// check budget
		$team = TeamsDataService::getTeamSummaryById($this->_websoccer, $this->_db, $teamId);
		if ($team['team_budget'] <= $building['costs']) {
			throw new Exception($this->_i18n->getMessage('stadiumenvironment_build_err_too_expensive'));
		}

		// check if already exists in team
		$result = $this->_db->querySelect('*', $dbPrefix . '_buildings_of_team', 'team_id = %d AND building_id = %d', array($teamId, $buildingId));
		$buildingExists = $result->fetch_array();
		$result->free();
		if ($buildingExists) {
			throw new Exception($this->_i18n->getMessage('stadiumenvironment_build_err_already_exists'));
		}

		// A required predecessor must exist and its construction must be completed.
		// Invalid legacy self-references are treated as no prerequisite. Task 1018
		// already repairs building 14 by SQL, but the runtime must remain safe if
		// that one-time SQL has not yet been executed on an instance.
		$requiredBuildingId = (int) $building['required_building_id'];
		if ($requiredBuildingId > 0 && $requiredBuildingId !== $buildingId) {
			$result = $this->_db->querySelect(
				'*',
				$dbPrefix . '_buildings_of_team',
				'team_id = %d AND building_id = %d AND construction_deadline <= %d',
				array($teamId, $requiredBuildingId, $this->_websoccer->getNowAsTimestamp())
			);
			$requiredBuildingCompleted = $result->fetch_array();
			$result->free();

			if (!$requiredBuildingCompleted) {
				throw new Exception($this->_i18n->getMessage('stadiumenvironment_build_err_requires_building'));
			}
		}

		// check premium costs
		if ($building['premiumfee'] > $user->premiumBalance) {
			throw new Exception($this->_i18n->getMessage('stadiumenvironment_build_err_premium_balance'));
		}

		// withdraw costs
		BankAccountDataService::debitAmount($this->_websoccer, $this->_db, $teamId, $building['costs'],
			'building_construction_fee_subject', $building['name']);

		// place order
		$constructionDeadline = $this->_websoccer->getNowAsTimestamp() + $building['construction_time_days'] * 24 * 3600;
		$this->_db->queryInsert(array(
				'building_id' => $buildingId,
				'team_id' => $teamId,
				'construction_deadline' => $constructionDeadline
				), $dbPrefix . '_buildings_of_team');

		// withdraw premium fee
		if ($building['premiumfee']) {
			PremiumDataService::debitAmount($this->_websoccer, $this->_db, $user->id, $building['premiumfee'], "order-building");
		}

		// fan popularity effects are applied only after construction has finished.
		// See StadiumEnvironmentPlugin::applyCompletedFanPopularityBuildings().

		// success message
		$this->_websoccer->addFrontMessage(new FrontMessage(MESSAGE_TYPE_SUCCESS,
				$this->_i18n->getMessage("stadiumenvironment_build_success"),
				""));

		return null;
	}
}

?>
