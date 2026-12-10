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
define("NOTIFICATION_TYPE", "transferoffer");
define("NOTIFICATION_TARGETPAGE", "transferoffers");
define("NOTIFICATION_TARGETPAGE_MYOFFERS", "myoffers");

/**
 * Data service for processing direct transfers. Direct transfers are player transfers which are agreed outside of the
 * official transfer market.
 */
class DirectTransfersDataService {
	
	/**
	 * Creates a new direct transfer offer and notifications.
	 * 
	 * @param WebSoccer $websoccer Application context
	 * @param DbConnection $db DB connection.
	 * @param int $playerId ID of player to transfer.
	 * @param int $senderUserId ID of user who made the offer.
	 * @param int $senderClubId ID of user's team.
	 * @param int $receiverUserId ID of player's manager.
	 * @param int $receiverClubId ID of player's team.
	 * @param int $offerAmount amount to offer.
	 * @param string $offerMessage optional message from user.
	 * @param int $offerPlayerId1 optional ID of an exchange player.
	 * @param int $offerPlayerId2 another optional ID of an exchange player.
	 */
	public static function createTransferOffer(WebSoccer $websoccer, DbConnection $db, $playerId, 
			$senderUserId, $senderClubId, $receiverUserId, $receiverClubId,
			$offerAmount, $offerMessage, $offerPlayerId1 = null, $offerPlayerId2 = null) {
		
		$now = $websoccer->getNowAsTimestamp();
		$table = $websoccer->getConfig("db_prefix") . "_transfer_offer";

		$columns = array(
				"player_id" => $playerId,
				"sender_user_id" => $senderUserId,
				"sender_club_id" => $senderClubId,
				"receiver_club_id" => $receiverClubId,
				"submitted_date" => $now,
				"offer_amount" => $offerAmount,
				"offer_message" => $offerMessage,
				"offer_player1" => (int) $offerPlayerId1,
				"offer_player2" => (int) $offerPlayerId2,
				"rejected_date" => 0,
				"rejected_message" => null,
				"rejected_allow_alternative" => "0",
				"admin_approval_pending" => "0"
		);

		// One active direct offer per player and sending club. A revision updates
		// the existing row so references and the offer ID remain stable.
		$result = $db->querySelect("id", $table,
				"player_id = %d AND sender_club_id = %d AND rejected_date = 0 AND admin_approval_pending = '0' ORDER BY submitted_date DESC, id DESC",
				array($playerId, $senderClubId), 1);
		$existingOffer = $result->fetch_array();
		$result->free();

		if ($existingOffer && !empty($existingOffer["id"])) {
			$offerId = (int) $existingOffer["id"];
			$db->queryUpdate($columns, $table, "id = %d", $offerId);

			// Remove legacy duplicates that may have been created before this fix.
			$db->queryDelete($table,
					"player_id = %d AND sender_club_id = %d AND rejected_date = 0 AND admin_approval_pending = '0' AND id <> %d",
					array($playerId, $senderClubId, $offerId));
		} else {
			$db->queryInsert($columns, $table);
			$offerId = (int) $db->getLastInsertedId();
		}
		
		$exchangePlayers = array();
		if ((int) $offerPlayerId1 > 0) {
			$exchangePlayers[] = TransferMessagesDataService::getPlayerReference($websoccer, $db, $offerPlayerId1);
		}
		if ((int) $offerPlayerId2 > 0) {
			$exchangePlayers[] = TransferMessagesDataService::getPlayerReference($websoccer, $db, $offerPlayerId2);
		}
		TransferMessagesDataService::createOfferReceived(
			$websoccer,
			$db,
			$receiverUserId,
			$playerId,
			$senderClubId,
			$receiverClubId,
			$offerAmount,
			array('offer_message' => $offerMessage, 'exchange_players' => $exchangePlayers)
		);

		return (int) $offerId;
	}

	/**
	 * Evaluates a cash offer submitted by a human manager to a CPU partner club.
	 * The partnership allows the approach, but the CPU may still reject it.
	 *
	 * @return string accepted, rejected or pending
	 */
	public static function evaluateComputerPartnershipOffer(WebSoccer $websoccer, DbConnection $db, I18n $i18n, $offerId) {
		$offerId = (int) $offerId;
		if ($offerId < 1) {
			return 'pending';
		}

		$table = $websoccer->getConfig('db_prefix') . '_transfer_offer';
		$result = $db->querySelect('*', $table, 'id = %d', $offerId, 1);
		$offer = $result->fetch_array();
		$result->free();
		if (!$offer || (int) $offer['sender_user_id'] < 1) {
			return 'pending';
		}

		$receiver = TeamsDataService::getTeamSummaryById($websoccer, $db, (int) $offer['receiver_club_id']);
		if (!$receiver || (int) $receiver['user_id'] > 0
				|| !class_exists('ClubPartnershipDataService')
				|| !ClubPartnershipDataService::isActivePartnershipBetween($websoccer, $db, (int) $offer['sender_club_id'], (int) $offer['receiver_club_id'])) {
			return 'pending';
		}

		$player = PlayersDataService::getPlayerById($websoccer, $db, (int) $offer['player_id']);
		$minimumSize = max(11, (int) $websoccer->getConfig('transfermarket_min_teamsize'));
		$receiverSize = TeamsDataService::getTeamSize($websoccer, $db, (int) $offer['receiver_club_id']);
		$marketValue = $player ? (int) PlayersDataService::getMarketValue($websoccer, $db, $player) : 0;
		$minimumPrice = max(100000, $marketValue);
		$acceptancePrice = (int) round($minimumPrice * mt_rand(90, 108) / 100);
		$canSell = $player
			&& (int) $player['team_id'] === (int) $offer['receiver_club_id']
			&& (int) $player['player_unsellable'] !== 1
			&& $receiverSize > $minimumSize;

		if ($canSell && (int) $offer['offer_amount'] >= $acceptancePrice) {
			return self::executeTransferFromOffer($websoccer, $db, $offerId) ? 'accepted' : 'pending';
		}

		$reason = $i18n->getMessage('transferoffer_partner_cpu_rejection_reason');
		$db->queryUpdate(array(
			'rejected_date' => $websoccer->getNowAsTimestamp(),
			'rejected_message' => $reason,
			'rejected_allow_alternative' => '1'
		), $table, 'id = %d', $offerId);
		TransferMessagesDataService::createOfferRejected(
			$websoccer,
			$db,
			(int) $offer['sender_user_id'],
			(int) $offer['player_id'],
			(int) $offer['receiver_club_id'],
			(int) $offer['sender_club_id'],
			$reason
		);
		return 'rejected';
	}

	/**
	 * Checks whether the player has an open or accepted pre-contract.
	 */
	public static function hasPrecontract(WebSoccer $websoccer, DbConnection $db, $playerId) {
		return PlayerPrecontractDataService::getOpenOfferCount($websoccer, $db, (int) $playerId) > 0
			|| PlayerPrecontractDataService::hasAcceptedAgreement($websoccer, $db, (int) $playerId);
	}

	/**
	 * Circumstances may have changed since the offer has been submitted. Checks loan, transfer blockade and
	 * pre-contract of all involved players and the current budget of the buying club. (CM23 Task 1216)
	 *
	 * @param array $offer row of table transfer_offer.
	 * @return array|NULL message key and message parameter or NULL if the transfer may be executed.
	 */
	public static function getTransferObstacle(WebSoccer $websoccer, DbConnection $db, $offer) {
		foreach (array('player_id', 'offer_player1', 'offer_player2') as $column) {
			$playerId = (int) $offer[$column];
			if ($playerId < 1) {
				continue;
			}
			$reference = TransferMessagesDataService::getPlayerReference($websoccer, $db, $playerId);

			if (TransferBlockadeDataService::isBlocked($websoccer, $db, $playerId)) {
				if ($column !== 'player_id') {
					return array('key' => 'transferoffer_err_exchangeplayer_transferstop', 'param' => $reference['name']);
				}
				if (TransferBlockadeDataService::isOnLoan($websoccer, $db, $playerId)) {
					return array('key' => 'transfer_blocked_player_on_loan', 'param' => null);
				}
				return array('key' => 'transfer_blockade_active',
					'param' => TransferBlockadeDataService::getRemainingDays($websoccer, $db, $playerId));
			}

			if (self::hasPrecontract($websoccer, $db, $playerId)) {
				return array('key' => 'transferoffer_err_precontract', 'param' => $reference['name']);
			}
		}

		$result = $db->querySelect('name, finanz_budget', $websoccer->getConfig('db_prefix') . '_verein', 'id = %d',
			(int) $offer['sender_club_id'], 1);
		$buyer = $result->fetch_array();
		$result->free();
		if ($buyer && (float) $buyer['finanz_budget'] < (float) $offer['offer_amount']) {
			return array('key' => 'transferoffer_accept_err_buyer_budget', 'param' => $buyer['name']);
		}

		return null;
	}

	/**
	 * Deletes open direct offers whose player does not play for the receiving club any more (sold, released,
	 * on loan). They can never be accepted, but would stay visible and block new partner offers. (CM23 Task 1216)
	 *
	 * @param int $playerId optional, only offers for this player.
	 * @return int number of deleted offers.
	 */
	public static function deleteOrphanedOffers(WebSoccer $websoccer, DbConnection $db, $playerId = 0) {
		$prefix = $websoccer->getConfig('db_prefix');
		$sql = "DELETE O FROM " . $prefix . "_transfer_offer AS O"
			. " INNER JOIN " . $prefix . "_spieler AS P ON P.id = O.player_id"
			. " WHERE O.rejected_date = 0 AND (P.verein_id IS NULL OR P.verein_id <> O.receiver_club_id)";
		if ((int) $playerId > 0) {
			$sql .= " AND O.player_id = " . (int) $playerId;
		}
		$db->executeQuery($sql);
		return max(0, (int) $db->connection->affected_rows);
	}

	/**
	 * Executes a transfer according to direct transfer offer. Deletes all offers for this player on success.
	 * 
	 * @param WebSoccer $websoccer application context.
	 * @param DbConnection $db DB connection.
	 * @param unknown $offerId id of direct transfer offer.
	 */
	public static function executeTransferFromOffer(WebSoccer $websoccer, DbConnection $db, $offerId) {
		
		// offer data
		$result = $db->querySelect("*", $websoccer->getConfig("db_prefix") . "_transfer_offer", "id = %d", $offerId);
		$offer = $result->fetch_array();
		$result->free();
		
		if (!$offer) {
			return false;
		}

		$player = PlayersDataService::getPlayerById($websoccer, $db, $offer["player_id"]);
		if (!$player
				|| (int) $player["team_id"] !== (int) $offer["receiver_club_id"]
				|| (int) $offer["sender_club_id"] === (int) $offer["receiver_club_id"]) {
			$db->queryDelete($websoccer->getConfig("db_prefix") . "_transfer_offer", "id = %d", $offerId);
			return false;
		}
		
		$currentTeam = TeamsDataService::getTeamSummaryById($websoccer, $db, $offer["receiver_club_id"]);
		$targetTeam = TeamsDataService::getTeamSummaryById($websoccer, $db, $offer["sender_club_id"]);
		if (!$currentTeam || !$targetTeam) {
			$db->queryDelete($websoccer->getConfig("db_prefix") . "_transfer_offer", "id = %d", $offerId);
			return false;
		}
		
		// move player (and create transfer log)
		self::_transferPlayer($websoccer, $db, $offer["player_id"], $offer["sender_club_id"], $offer["sender_user_id"], 
				$currentTeam["user_id"], $offer["receiver_club_id"], $offer["offer_amount"], $offer["offer_player1"], $offer["offer_player2"]);
		
		// credit amount
		BankAccountDataService::creditAmount($websoccer, $db, $offer["receiver_club_id"], $offer["offer_amount"], "directtransfer_subject", 
			$targetTeam["team_name"]);
		
		// debit amount
		BankAccountDataService::debitAmount($websoccer, $db, $offer["sender_club_id"], $offer["offer_amount"], "directtransfer_subject", 
			$currentTeam["team_name"]);
		
		// move exchange players
		if ($offer["offer_player1"]) {
			self::_transferPlayer($websoccer, $db, $offer["offer_player1"], $offer["receiver_club_id"], $currentTeam["user_id"],
					$targetTeam["user_id"], $offer["sender_club_id"], 0, $offer["player_id"]);
		}
		if ($offer["offer_player2"]) {
			self::_transferPlayer($websoccer, $db, $offer["offer_player2"], $offer["receiver_club_id"], $currentTeam["user_id"],
					$targetTeam["user_id"], $offer["sender_club_id"], 0, $offer["player_id"]);
		}
		
		// delete offer and other offers for this player
		$db->queryDelete($websoccer->getConfig("db_prefix") . "_transfer_offer", "player_id = %d", $offer["player_id"]);
		foreach (array((int) $offer["offer_player1"], (int) $offer["offer_player2"]) as $exchangePlayerId) {
			if ($exchangePlayerId > 0) {
				self::deleteOrphanedOffers($websoccer, $db, $exchangePlayerId);
			}
		}
		
		$exchangePlayers = array();
		if ((int) $offer['offer_player1'] > 0) {
			$exchangePlayers[] = TransferMessagesDataService::getPlayerReference($websoccer, $db, $offer['offer_player1']);
		}
		if ((int) $offer['offer_player2'] > 0) {
			$exchangePlayers[] = TransferMessagesDataService::getPlayerReference($websoccer, $db, $offer['offer_player2']);
		}
		TransferMessagesDataService::createTransferCompleted(
			$websoccer,
			$db,
			$offer['player_id'],
			$offer['receiver_club_id'],
			$offer['sender_club_id'],
			$offer['offer_amount'],
			!empty($currentTeam['user_id']) ? $currentTeam['user_id'] : 0,
			!empty($offer['sender_user_id']) ? $offer['sender_user_id'] : 0,
			array('exchange_players' => $exchangePlayers, 'offer_message' => $offer['offer_message'])
		);

		TransfermarketDataService::awardUserForTrades($websoccer, $db, $currentTeam["user_id"]);
		TransfermarketDataService::awardUserForTrades($websoccer, $db, $offer["sender_user_id"]);
		return true;
	}
	
	private static function _transferPlayer(WebSoccer $websoccer, DbConnection $db, $playerId, 
			$targetClubId, $targetUserId, $currentUserId, $currentClubId, $amount, 
			$exchangePlayer1 = 0, $exchangePlayer2 = 0) {
        $playerColumns = array(
            "verein_id" => $targetClubId,
            "vertrag_spiele" => $websoccer->getConfig("transferoffers_contract_matches")
        );
        TransferBlockadeDataService::addCompletedTransferColumns($websoccer, $playerColumns);

		$db->queryUpdate(
            $playerColumns,
				$websoccer->getConfig("db_prefix") . "_spieler",
            "id = %d",
            $playerId
        );
		
		// create log
		$db->queryInsert(array(
				"bid_id" => 0,
				"datum" => $websoccer->getNowAsTimestamp(),
				"spieler_id" => $playerId,
				"seller_user_id" => $currentUserId,
				"seller_club_id" => $currentClubId,
				"buyer_user_id" => $targetUserId,
				"buyer_club_id" => $targetClubId,
				"directtransfer_amount" => $amount,
				"directtransfer_player1" => $exchangePlayer1,
				"directtransfer_player2" => $exchangePlayer2
				), $websoccer->getConfig("db_prefix") . "_transfer");
		$transferId = (int) $db->getLastInsertedId();

		if (class_exists('BadgeAwardService') && (int) $amount > 0 && (int) $currentUserId > 0) {
			BadgeAwardService::processTransferSale(
				$websoccer,
				$db,
				(int) $currentUserId,
				(int) $currentClubId,
				(int) $playerId,
				(int) $amount,
				$transferId
			);
		}

		if (class_exists('FanPressureDataService')) {
			FanPressureDataService::processTransfer(
				$websoccer,
				$db,
				I18n::getInstance($websoccer->getConfig('supported_languages')),
				$playerId,
				$currentClubId,
				$targetClubId,
				$amount
			);
		}
	}
	
	/**
	 * 
	 * @param WebSoccer $websoccer Application context.
	 * @param DbConnection $db DB Connection.
	 * @param int $clubId ID of club which received offers
	 * @return int number of received offers.
	 */
	public static function countReceivedOffers(WebSoccer $websoccer, DbConnection $db, $clubId) {
	
		$columns = "COUNT(*) AS hits";
	
		$fromTable = $websoccer->getConfig("db_prefix") . "_transfer_offer";
	
		$whereCondition = "receiver_club_id = %d AND (rejected_date = 0 OR admin_approval_pending = '1')";
	
		$result = $db->querySelect($columns, $fromTable, $whereCondition, $clubId);
		$players = $result->fetch_array();
		$result->free();
	
		if (isset($players["hits"])) {
			return $players["hits"];
		}
	
		return 0;
	}
	
	/**
	 * 
	 * @param WebSoccer $websoccer Application context.
	 * @param DbConnection $db DB connection.
	 * @param int $startIndex start index (pagination)
	 * @param int $entries_per_page number of rows per page (pagination)
	 * @param int $clubId ID of club
	 * @return array received offers
	 */
	public static function getReceivedOffers(WebSoccer $websoccer, DbConnection $db, $startIndex, $entries_per_page, $clubId) {
		$whereCondition = "O.receiver_club_id = %d AND (O.rejected_date = 0 OR O.admin_approval_pending = '1')";
		$parameters = array($clubId);
		
		return self::_queryOffers($websoccer, $db, $startIndex, $entries_per_page, $whereCondition, $parameters);
	}
	
	/**
	 *
	 * @param WebSoccer $websoccer Application context.
	 * @param DbConnection $db DB Connection.
	 * @param int $clubId ID of club which sent offers
	 * @param int $userId ID of user which sent offers
	 * @return int nmuber of sent offers.
	 */
	public static function countSentOffers(WebSoccer $websoccer, DbConnection $db, $clubId, $userId) {
	
		$columns = "COUNT(*) AS hits";
	
		$fromTable = $websoccer->getConfig("db_prefix") . "_transfer_offer";
	
		// Must match getSentOffers(): sent offers are listed per club, so the count
		// may not filter by sender_user_id either (partner fix 2026-11-25).
		$whereCondition = "sender_club_id = %d";
	
		$result = $db->querySelect($columns, $fromTable, $whereCondition, array($clubId));
		$players = $result->fetch_array();
		$result->free();
	
		if (isset($players["hits"])) {
			return $players["hits"];
		}
	
		return 0;
	}
	
	/**
	 *
	 * @param WebSoccer $websoccer Application context.
	 * @param DbConnection $db DB connection.
	 * @param int $startIndex start index (pagination)
	 * @param int $entries_per_page number of rows per page (pagination)
	 * @param int $clubId ID of club which sent offers
	 * @param int $userId ID of user which sent offers
	 * @return array sent offers
	 */
	public static function getSentOffers(WebSoccer $websoccer, DbConnection $db, $startIndex, $entries_per_page, $clubId, $userId) {
		//$whereCondition = "O.sender_club_id = %d AND O.sender_user_id = %d";
	    $whereCondition = "O.sender_club_id = %d";
		//$parameters = array($clubId, $userId);
	    $parameters = array($clubId);
	
		return self::_queryOffers($websoccer, $db, $startIndex, $entries_per_page, $whereCondition, $parameters);
	}
	
	private static function _queryOffers(WebSoccer $websoccer, DbConnection $db, $startIndex, $entries_per_page, $whereCondition, $parameters) {
		$columns = array(
				"O.id" => "offer_id",
				"O.submitted_date" => "offer_submitted_date",
				"O.offer_amount" => "offer_amount",
				"O.offer_message" => "offer_message",
				"O.rejected_date" => "offer_rejected_date",
				"O.rejected_message" => "offer_rejected_message",
				"O.rejected_allow_alternative" => "offer_rejected_allow_alternative",
				"O.admin_approval_pending" => "offer_admin_approval_pending",
				"P.id" => "player_id",
				"P.vorname" => "player_firstname",
				"P.nachname" => "player_lastname",
				"P.kunstname" => "player_pseudonym",
				"P.vertrag_gehalt" => "player_salary",
				"P.marktwert" => "player_marketvalue",
				"P.w_staerke" => "player_strength",
				"P.w_technik" => "player_strength_technique",
				"P.w_kondition" => "player_strength_stamina",
				"P.w_frische" => "player_strength_freshness",
				"P.w_zufriedenheit" => "player_strength_satisfaction",
				"P.position_main" => "player_position_main",
				"P.transfermarkt" => "player_on_transfermarket",
				"O.sender_user_id" => "sender_user_id",
				"SU.nick" => "sender_user_name",
				"SC.id" => "sender_club_id",
				"SC.name" => "sender_club_name",
				"RU.id" => "receiver_user_id",
				"RU.nick" => "receiver_user_name",
				"RC.id" => "receiver_club_id",
				"RC.name" => "receiver_club_name",
				"EP1.id" => "explayer1_id",
				"EP1.vorname" => "explayer1_firstname",
				"EP1.nachname" => "explayer1_lastname",
				"EP1.kunstname" => "explayer1_pseudonym",
				"EP2.id" => "explayer2_id",
				"EP2.vorname" => "explayer2_firstname",
				"EP2.nachname" => "explayer2_lastname",
				"EP2.kunstname" => "explayer2_pseudonym"
		);
		
		$fromTable = $websoccer->getConfig("db_prefix") . "_transfer_offer AS O";
		$fromTable .= " INNER JOIN " . $websoccer->getConfig("db_prefix") . "_spieler AS P ON P.id = O.player_id";
		//$fromTable .= " INNER JOIN " . $websoccer->getConfig("db_prefix") . "_user AS SU ON SU.id = O.sender_user_id";
		$fromTable .= " INNER JOIN " . $websoccer->getConfig("db_prefix") . "_verein AS SC ON SC.id = O.sender_club_id";
		$fromTable .= " INNER JOIN " . $websoccer->getConfig("db_prefix") . "_verein AS RC ON RC.id = O.receiver_club_id";
		// LEFT JOIN: CPU clubs (user_id 0/NULL) have no user row. With an INNER JOIN, offers
		// to CPU partner clubs disappeared from the "sent" list (partner fix 2026-11-25).
		$fromTable .= " LEFT JOIN " . $websoccer->getConfig("db_prefix") . "_user AS RU ON RU.id = RC.user_id";
		$fromTable .= " LEFT JOIN " . $websoccer->getConfig("db_prefix") . "_user AS SU ON SU.id = O.sender_user_id";
		$fromTable .= " LEFT JOIN " . $websoccer->getConfig("db_prefix") . "_spieler AS EP1 ON EP1.id = O.offer_player1";
		$fromTable .= " LEFT JOIN " . $websoccer->getConfig("db_prefix") . "_spieler AS EP2 ON EP2.id = O.offer_player2";
		
		$whereCondition .= " ORDER BY O.submitted_date DESC";
		
		$limit = $startIndex .",". $entries_per_page;
		
		$offers = array();
		$result = $db->querySelect($columns, $fromTable, $whereCondition, $parameters, $limit);
		while ($offer = $result->fetch_array()) {
			$offer["player_marketvalue"] = PlayersDataService::getMarketValue($websoccer, $db, $offer);
			$offers[] = $offer;
		}
		$result->free();
		
		return $offers;
	}
	
}
?>