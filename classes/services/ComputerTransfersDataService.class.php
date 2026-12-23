<?php
// CM23 | 2026-09-09 | Revision 1 | CPU transfer offer generation fix

class ComputerTransfersDataService {

    const MAX_SQUAD_SIZE = 23;
    const MAX_OFFERS = 3; // fallback; configurable
    const MAX_LENDING_OFFERS_PER_TEAM = 3;
    const MAX_BORROWED_PLAYERS_PER_TEAM = 2;
    const MIN_SQUAD_SIZE_AFTER_LENDING = 20;
    const MIN_SQUAD_SIZE_BEFORE_BORROWING = 20;
    // Hard upper limit for borrowing: a loan must never grow the squad beyond this.
    // Default squads have 23 players, so this must be clearly above MAX_SQUAD_SIZE,
    // otherwise no computer team would ever borrow (and user clubs never get requests).
    const MAX_SQUAD_SIZE_BEFORE_BORROWING = 28;
    const CPU_LOAN_OFFER_DURATION_DAYS = 7;
    const CPU_LOAN_OFFER_COOLDOWN_DAYS = 20;
    const CPU_LOAN_REQUEST_EXPIRY_DAYS = 10;
    const TRANSFER_DURATION_DAYS = 1;
    const MAX_PERCENTAGE_PLAYERS_ON_TL = 2;
    const MAX_PLAYERS_ON_TL = 800; // fallback; runtime value is read from config.inc.php

    // Computer offers shall normally stay close to player market value.
    // In a small number of cases the limits are widened a little to keep the market dynamic.
    const CPU_MARKET_VALUE_MIN_RATIO = 0.70;
    const CPU_MARKET_VALUE_MAX_RATIO = 1.15;
    const CPU_MARKET_VALUE_EXCEPTION_CHANCE = 15;
    const CPU_MARKET_VALUE_EXCEPTION_MIN_RATIO = 0.60;
    const CPU_MARKET_VALUE_EXCEPTION_MAX_RATIO = 1.30;
    const CPU_LOAN_FEE_MIN_MARKET_RATIO = 0.005;
    const CPU_LOAN_FEE_MAX_MARKET_RATIO = 0.030;

    CONST MAX_OFFER_DEVIATION = 1.15;

    private static $logger;
    private static $lastBid = array('reject_reason' => '', 'amount' => 0, 'hand_money' => 0, 'salary' => 0, 'offer_id' => 0, 'is_raise' => 0);

    public static function setLogger($logger) {
        self::$logger = $logger;
    }

	public static function executeComputerBids(WebSoccer $websoccer, DbConnection $db, $executeOpenTransfers = true) {

	    if ($executeOpenTransfers) {
	        TransfermarketDataService::executeOpenTransfers($websoccer, $db);
	    }

	    $MAX_PLAYERS_ON_TL = $websoccer->getConfig("transfermarket_max_players_on_tl");

	    // TL time expired
	    self::TLExpired($websoccer, $db);

	    // delete offers if not on TL and clean invalid or duplicate CPU offers
	    self::offerButNotONTL($websoccer, $db);
	    self::cleanupComputerTransferOffers($websoccer, $db);

		$now = $websoccer->getNowAsTimestamp();
		$teamsPerRun = max(1, self::getOptionalConfigInt($websoccer, 'computer_transfers_teams_per_run', 100));
		$maxOffersPerTeam = max(1, self::getOptionalConfigInt($websoccer, 'computer_transfers_max_active_offers_per_team', self::MAX_OFFERS));
		$maxOffersPerPlayer = max(1, self::getOptionalConfigInt($websoccer, 'computer_transfers_max_offers_per_player', self::MAX_OFFERS));
		self::deleteTooManyOffers($websoccer, $db, $maxOffersPerPlayer);
		self::deleteTooManyTeamOffers($websoccer, $db, $maxOffersPerTeam);
		$teamIds = self::getComputerControlledTeams($websoccer, $db, $teamsPerRun);

		// --- Managing Transfer List (only if condition is met) ---
		$playersOnTL = self::getNumberOfPlayersOnTL($websoccer, $db);

		echo"[executeComputerBids]: ONTL: ". $playersOnTL ." - MAXONTL: ". $MAX_PLAYERS_ON_TL ."\n";

		if($playersOnTL<$MAX_PLAYERS_ON_TL) {
		//if ((($playersOnTL / $totalPlayers) < self::MAX_PERCENTAGE_PLAYERS_ON_TL) || ($playersOnTL < self::MAX_PLAYERS_ON_TL)) {
			foreach ($teamIds as $teamId) {
				self::setTeamTargets($websoccer, $db, $teamId); // CM23 Task 1209: Zielwerte aus der Formation
				$squad = self::getTeamSquad($websoccer, $db, $teamId);

				// If the squad size exceeds MAX_SQUAD_SIZE, manage transfer list
				if (count($squad) > self::MAX_SQUAD_SIZE) {
					self::manageTransferList($websoccer, $db, $teamId, $squad);
				}
			}
			self::resetTeamTargets();
		}

		// --- Managing loans: all computer-controlled teams may offer and borrow players. ---
		if ($websoccer->getConfig("lending_enabled")) {
			self::expireOldComputerLoanOffers($websoccer, $db);
			self::enforceComputerLoanListingLimit($websoccer, $db);
			self::expireOldComputerLoanRequests($websoccer, $db);

			$loanTeamIds = self::getComputerControlledTeamsForLoans($websoccer, $db);
			foreach ($loanTeamIds as $teamId) {
				self::setTeamTargets($websoccer, $db, $teamId); // CM23 Task 1209
				self::manageLendingList($websoccer, $db, $teamId);
				self::borrowLendablePlayer($websoccer, $db, $teamId);
			}
			self::resetTeamTargets();
		}

		// --- Bidding on Players (always runs) ---
        foreach ($teamIds as $teamId) {
            self::setTeamTargets($websoccer, $db, $teamId); // CM23 Task 1209: Zielwerte aus der Formation
            PlayerPrecontractDataService::createComputerOffers($websoccer, $db, $teamId);

            // CM23 Task 1208: Verkaeufe der CPU-Wirtschaft (Notverkauf, Gehaltsgrenze, Ausbildungsverein), nur im Modus live
            if (self::isEconomyLive($websoccer)) {
                $saleReason = ComputerEconomyManagerService::manageSales($websoccer, $db, $teamId);
                if ($saleReason !== '') {
                    echo "[CPU economy] team " . (int) $teamId . " listed a player: " . $saleReason . "\n";
                }
            }

			$budget = self::getTeamBudget($websoccer, $db, $teamId);
			$currentOffers = self::getTeamOfferCount($websoccer, $db, $teamId);
			$squad = self::getLoanRelevantTeamSquad($websoccer, $db, $teamId);

			// The squad planner logic starts with squad needs. Use the full active squad here,
			// not only older players, so recent transfers do not create false shortages.

			$teamStrength = self::calculateAverageStrength($squad);
			$positionsCount = self::countPositions($squad);
			$transferNeeds = self::getPositionNeeds($positionsCount);
			$traitNeeds = self::getTraitNeedsForTeam($websoccer, $db, $teamId);
			$playersOnMarket = self::getPlayersOnTransferMarket($websoccer, $db);
			$ownOffers = self::getTeamComputerOfferPlayerIds($websoccer, $db, $teamId);

			// CM23 Task 1209: Spielphilosophie. Spieler, die zum taktischen Stil passen, werden zuerst geprueft.
			$teamStyle = self::getTeamTacticalStyle($websoccer, $db, $teamId);
			foreach ($playersOnMarket as $index => $marketPlayer) {
				$playersOnMarket[$index]['cpu_style_fit'] = self::getStyleFit($websoccer, $db, $teamStyle, $marketPlayer);
			}
			usort($playersOnMarket, function ($a, $b) { return $b['cpu_style_fit'] <=> $a['cpu_style_fit']; });
			$strategy = self::isEconomyLive($websoccer) ? self::getTeamCpuStrategy($websoccer, $db, $teamId) : '';
			$biddedPositions = array();

			// CM23 2026-10-12: Entscheidungs-Log (Kontext + Gebote + Stichprobe der Alternativen)
			$dlog = class_exists('TransferDecisionLogDataService')
				? TransferDecisionLogDataService::begin($websoccer, $db, 'cpu_main', $teamId, array(
					'active_offers' => $currentOffers,
					'market_size' => count($playersOnMarket),
					'trait_needs' => is_array($traitNeeds) ? count($traitNeeds) : 0))
				: null;

			foreach ($playersOnMarket as $player) {
				if ($player['transfermarkt'] == '1') {
					if ((int) $player['verein_id'] === (int) $teamId) continue;

					// CM23 2026-09-28: like a user, a CPU club may raise its own bid once it has
					// been outbid. A raise does not count as an additional active offer.
					$hasOwnOffer = isset($ownOffers[(int) $player['id']]);
					if (!$hasOwnOffer && $currentOffers >= $maxOffersPerTeam) {
						if ($dlog) TransferDecisionLogDataService::record($dlog, $player, 'skip_team_offer_limit');
						continue;
					}

					$traitNeedScore = self::scorePlayerForTraitNeeds($websoccer, $db, $player, $traitNeeds);
					$logExtra = array('trait_need_score' => $traitNeedScore);
					if (!self::positionFitsTransferNeeds($player, $transferNeeds, $squad, $traitNeedScore)) {
						if ($dlog) TransferDecisionLogDataService::record($dlog, $player, 'skip_position', $logExtra);
						continue;
					}

					// Compare like with like. The squad average above uses the four current
					// core values, therefore a market candidate must use the same scale.
					// calculatePlayerStrength2() additionally multiplies by the remaining
					// contract duration and made otherwise suitable players appear too weak.
					$playerStrength = self::calculatePlayerStrengthX($player);

					// CM23 Task 1209: Dringlichkeit vor der Staerkepruefung. Eine Position unter dem Bedarf der Startelf
					// muss besetzt werden, auch wenn kein Spieler in der ueblichen Staerkespanne angeboten wird.
					$urgency = self::getTransferUrgency($player, $positionsCount, $transferNeeds, $teamStrength, $playerStrength);
					$logExtra['urgency'] = $urgency;
					$logExtra['style_fit'] = (int) $player['cpu_style_fit'];

					// Check if player's strength is within the acceptable range
					if (!self::isStrengthAcceptable($playerStrength, $teamStrength, $urgency)) {
						if ($dlog) TransferDecisionLogDataService::record($dlog, $player, 'skip_strength', $logExtra);
						continue;
					}

					// CM23 Task 1210: der letzte freie Angebotsplatz bleibt fuer dringenden Bedarf (Dringlichkeit 2/3) reserviert,
					// damit Gelegenheitskaeufe der Formations-Logik nicht alle Plaetze wegnehmen.
					if (!$hasOwnOffer && $urgency < 2 && $maxOffersPerTeam > 1 && $currentOffers >= $maxOffersPerTeam - 1) {
						if ($dlog) TransferDecisionLogDataService::record($dlog, $player, 'skip_slot_reserved', $logExtra);
						continue;
					}

					// CM23 Task 1209: passt nicht zum Stil des Vereins -> nur bei dringendem Bedarf
					if ((int) $player['cpu_style_fit'] <= self::STYLE_FIT_POOR && $urgency < 2) {
						if ($dlog) TransferDecisionLogDataService::record($dlog, $player, 'skip_style', $logExtra);
						continue;
					}

					// CM23 Task 1209: Philosophie der Vereinsstrategie (nur Modus live)
					$philosophy = self::checkStrategyPhilosophy($strategy, $player, $urgency);
					if ($philosophy !== '') {
						if ($dlog) TransferDecisionLogDataService::record($dlog, $player, $philosophy, $logExtra);
						continue;
					}

					if (!$hasOwnOffer && self::countOffersForPlayerId($websoccer, $db, $player['id']) >= $maxOffersPerPlayer) {
						if ($dlog) TransferDecisionLogDataService::record($dlog, $player, 'skip_player_offer_limit', $logExtra);
						continue;
					}

					// All fairness rules (running auction, outbid the leader, same salary minimum,
					// same budget and anti-collusion checks as users) live in placeFairComputerBid().
					self::$_bidStyleBonus = self::getStyleBonus($player['cpu_style_fit'], $strategy, $player);
					$placed = self::placeFairComputerBid($websoccer, $db, $teamId, $player, 'cpu_main', $traitNeedScore, $urgency);
					self::$_bidStyleBonus = 0;
					if ($placed > 0) {
						$biddedPositions[$player['position']] = true;
					}
					if ($dlog) {
						TransferDecisionLogDataService::record($dlog, $player, $placed > 0 ? 'bid' : 'bid_rejected',
							array_merge($logExtra, self::getLastBidInfo()));
					}
					if ($placed > 0 && !$hasOwnOffer) {
						$ownOffers[(int) $player['id']] = true;
						self::deleteTooManyOffers($websoccer, $db, $maxOffersPerPlayer);
						self::deleteTooManyTeamOffers($websoccer, $db, $maxOffersPerTeam);
						$currentOffers++;
					}
				}
			}

			if ($dlog) TransferDecisionLogDataService::commit($websoccer, $db, $dlog);

			// CM23 Task 1209: Pflichtbesetzung. Liegt eine Position unter dem Bedarf der Startelf und gibt es dafuer
			// weder ein neues noch ein laufendes eigenes Gebot, wird der beste Jugendspieler dieser Position befoerdert.
			self::fillStartingGapsFromYouth($websoccer, $db, $teamId, $positionsCount, $biddedPositions);
		}
		self::resetTeamTargets();
	}

	/**
	 * CM23 2026-09-28 | Fair CPU bid. A CPU club follows the same rules as a user:
	 *  - only while the auction is running (users get "auction ended" afterwards),
	 *  - must beat the current leader under the shared ranking
	 *    (TransfermarketDataService::getBidRankingOrderSql()),
	 *  - free agents: hand money + contract, never a transfer fee (a fee would rank the bid
	 *    but is never charged for a player without club),
	 *  - salary and goal bonus at least +10 % (TransferBidController minimum),
	 *  - real budget (no factor) minus own leading bids, plus the salary reserve check,
	 *  - max. transactions between the two clubs within 30 days,
	 *  - transfer blockade and partnership first option.
	 * The leader that has been outbid is informed via TransferMessagesDataService.
	 *
	 * @return int offered value (fee + hand money), 0 if no bid was placed.
	 */
	public static function placeFairComputerBid(WebSoccer $websoccer, DbConnection $db, $teamId, $player, $source = 'cpu_main', $traitNeedScore = 0, $urgency = null) {
		self::$lastBid = array('reject_reason' => '', 'amount' => 0, 'hand_money' => 0, 'salary' => 0, 'offer_id' => 0, 'is_raise' => 0);
		$prefix = $websoccer->getConfig('db_prefix');
		$now = $websoccer->getNowAsTimestamp();
		$teamId = (int) $teamId;
		$playerId = (int) $player['id'];
		$sellerClubId = (int) $player['verein_id'];

		// 1) auction must still be running
		if ((string) $player['transfermarkt'] !== '1' || (int) $player['transfer_ende'] <= $now) {
			return self::rejectBid('auction_closed');
		}
		if ($sellerClubId === $teamId || $playerId < 1) {
			return self::rejectBid('invalid');
		}

		// 2) same blocking rules as for users
		if (TransferBlockadeDataService::isBlocked($websoccer, $db, $playerId)) {
			return self::rejectBid('blocked');
		}
		if (class_exists('ClubPartnershipDataService')) {
			$firstOptionLock = ClubPartnershipDataService::getProfessionalFirstOptionLock($websoccer, $db, $playerId, $teamId);
			if ($firstOptionLock && (!isset($firstOptionLock['can_use']) || $firstOptionLock['can_use'] !== '1')) {
				return self::rejectBid('first_option_lock');
			}
		}

		// 3) anti-collusion limit (users: transfermarket_max_transactions_between_users)
		if ($sellerClubId > 0) {
			$sellerUserId = self::getClubUserId($websoccer, $db, $sellerClubId);
			$maxTransactions = self::getOptionalConfigInt($websoccer, 'transfermarket_max_transactions_between_users', 0);
			if ($maxTransactions > 0) {
				$transactions = TransfermarketDataService::getTransactionsBetweenUsersOrClubs(
					$websoccer, $db, $sellerUserId, 0, $sellerClubId, $teamId);
				if ($transactions >= $maxTransactions) {
					return self::rejectBid('too_many_transactions');
				}
			}
		}

		// 4) own existing offer: a leading club does not bid against itself
		$previousHighest = TransfermarketDataService::getHighestBidForPlayer($websoccer, $db, $playerId);
		if (isset($previousHighest['bid_id']) && (int) $previousHighest['team_id'] === $teamId) {
			return self::rejectBid('already_leading');
		}
		$existingOfferId = self::getOwnComputerOfferId($websoccer, $db, $teamId, $playerId);

		// 5) contract: same minimum as users (+10 %), CPU adds 0-10 % on top
		$salary = (int) ceil((int) $player['vertrag_gehalt'] * (110 + rand(0, 10)) / 100);
		$goalBonus = min(32767, (int) ceil((int) $player['vertrag_torpraemie'] * (110 + rand(0, 10)) / 100));
		$contractMatches = mt_rand(40,60);

		$amount = 0;
		$handMoney = 0;

		if ($sellerClubId > 0) {
			// contracted player: transfer fee must beat the leader
			// CM23 Task 1208: im Modus live richtet sich der Hoechstpreis nach Dringlichkeit und Strategie
			$range = self::isEconomyLive($websoccer)
				? self::getLiveComputerBidRange($websoccer, $db, $teamId, $player, $traitNeedScore, ($urgency === null) ? 1 : $urgency)
				: self::getComputerBidRange($player, $traitNeedScore);
			if ($range === null) {
				return self::rejectBid('price_above_cpu_range');
			}
			$amount = (int) self::randomMoneyInRange($range['min'], $range['max']);
			if (isset($previousHighest['bid_id'])) {
				$required = (int) $previousHighest['amount'] + self::getMinimumRaise((int) $previousHighest['amount']);
				if ($amount < $required) {
					if ($required > $range['max']) {
						return self::rejectBid('outbid_too_expensive');
					}
					$amount = (int) (ceil($required / 100) * 100);
				}
			}
		} else {
			// free agent: hand money + contract value must beat the leader
			$marketValue = isset($player['marktwert']) ? (float) $player['marktwert'] : 0;
			if ($marketValue <= 0) {
				return self::rejectBid('no_market_value');
			}
			$maxHandMoney = (int) floor($marketValue * 0.12);
			$handMoney = (int) self::randomMoneyInRange($marketValue * 0.03, $marketValue * 0.08);
			$goalFactor = in_array($player['position'], array('Mittelfeld', 'Sturm'), true) ? 10 : 0;
			if (isset($previousHighest['bid_id'])) {
				$leaderValue = (int) $previousHighest['hand_money']
					+ (int) $previousHighest['contract_matches'] * (int) $previousHighest['contract_salary']
					+ $goalFactor * (int) $previousHighest['contract_goalbonus'];
				$ownContractValue = $contractMatches * $salary + $goalFactor * $goalBonus;
				$requiredHandMoney = $leaderValue - $ownContractValue + 100;
				if ($handMoney < $requiredHandMoney) {
					if ($requiredHandMoney > $maxHandMoney) {
						return self::rejectBid('outbid_too_expensive');
					}
					$handMoney = (int) (ceil($requiredHandMoney / 100) * 100);
				}
			}
		}

		if ($amount + $handMoney <= 0 && $sellerClubId > 0) {
			return self::rejectBid('zero_bid');
		}

		// 6) budget: identical rules to TransferBidController
		$budget = self::getTeamBudget($websoccer, $db, $teamId);
		$salarySum = self::getTeamSalarySum($websoccer, $db, $teamId);
		if ($budget < ($salarySum + $salary) * 2) {
			return self::rejectBid('salary_budget');
		}
		$committed = self::getCommittedLeadingBids($websoccer, $db, $teamId, $playerId);
		if (($amount + $handMoney + $committed) >= $budget) {
			return self::rejectBid('budget');
		}
		// CM23 Task 1208: im Modus live zusaetzlich Transfertopf, Gehaltsgrenze und Reserve der CPU-Wirtschaft
		if (self::isEconomyLive($websoccer)) {
			$economyReject = ComputerEconomyManagerService::checkComputerBid($websoccer, $db, $teamId, $amount + $handMoney, $salary, $committed);
			if ($economyReject !== '') {
				return self::rejectBid($economyReject);
			}
		}

		// 7) save (insert or raise own offer, like TransferBidController::saveBid)
		$columns = array(
			'spieler_id' => $playerId,
			'verein_id' => $teamId,
			'datum' => $now,
			'abloese' => (string) $amount,
			'handgeld' => (string) $handMoney,
			'vertrag_spiele' => $contractMatches,
			'vertrag_gehalt' => $salary,
			'vertrag_torpraemie' => (string) $goalBonus,
			'ishighest' => '0'
		);
		$table = $prefix . '_transfer_angebot';
		if ($existingOfferId > 0) {
			$db->queryUpdate($columns, $table, 'id = %d', $existingOfferId);
			$offerId = $existingOfferId;
		} else {
			$db->queryInsert($columns, $table);
			$offerId = (int) $db->getLastInsertedId();
		}

		self::$lastBid = array('reject_reason' => '', 'amount' => (int) $amount, 'hand_money' => (int) $handMoney,
			'salary' => (int) $salary, 'offer_id' => (int) $offerId, 'is_raise' => $existingOfferId > 0 ? 1 : 0);

		echo "- BID (". $source ."): ". $playerId ." fee ". $amount ." hand ". $handMoney ."\n";

		if (class_exists('TransferAuditDataService')) {
			TransferAuditDataService::logOfferPlaced($websoccer, $db, $playerId, $teamId, $source, $offerId);
		}

		// 8) ishighest + "outbid" message for a human leader
		TransfermarketDataService::refreshHighestBid($websoccer, $db, $playerId, $previousHighest);

		$playerData = PlayersDataService::getPlayerById($websoccer, $db, $playerId);
		if (!empty($playerData['team_user_id'])) {
			TransferMessagesDataService::createOfferReceived(
				$websoccer,
				$db,
				$playerData['team_user_id'],
				$playerId,
				$teamId,
				$playerData['team_id'],
				$amount,
				array(
					'hand_money' => (int) $handMoney,
					'contract_matches' => $contractMatches,
					'contract_salary' => (int) $salary,
					'contract_goal_bonus' => (int) $goalBonus
				)
			);
		}

		return $amount + $handMoney;
	}

	/**
	 * CM23 2026-10-12 | Ergebnis des letzten placeFairComputerBid()-Aufrufs fuer das Entscheidungs-Log:
	 * reject_reason ('' = Gebot abgegeben), amount, hand_money, salary, offer_id, is_raise.
	 */
	public static function getLastBidInfo() {
		return self::$lastBid;
	}

	private static function rejectBid($reason) {
		self::$lastBid['reject_reason'] = (string) $reason;
		return 0;
	}

	private static function getMinimumRaise($currentAmount) {
		// at least 1 % or 100, rounded to full hundreds
		return (int) max(100, ceil(($currentAmount * 0.01) / 100) * 100);
	}

	private static function getTeamComputerOfferPlayerIds(WebSoccer $websoccer, DbConnection $db, $teamId) {
		$query = "SELECT spieler_id FROM ". $websoccer->getConfig('db_prefix') ."_transfer_angebot
				  WHERE verein_id = '". (int) $teamId ."' AND (user_id IS NULL OR user_id <= 0)";
		$result = $db->executeQuery($query);
		$ids = array();
		while ($row = $result->fetch_assoc()) {
			$ids[(int) $row['spieler_id']] = true;
		}
		$result->free();
		return $ids;
	}

	private static function getOwnComputerOfferId(WebSoccer $websoccer, DbConnection $db, $teamId, $playerId) {
		$query = "SELECT id FROM ". $websoccer->getConfig('db_prefix') ."_transfer_angebot
				  WHERE verein_id = '". (int) $teamId ."' AND spieler_id = '". (int) $playerId ."'
				    AND (user_id IS NULL OR user_id <= 0)
				  ORDER BY datum DESC, id DESC LIMIT 1";
		$result = $db->executeQuery($query);
		$row = $result->fetch_assoc();
		$result->free();
		return isset($row['id']) ? (int) $row['id'] : 0;
	}

	private static function getClubUserId(WebSoccer $websoccer, DbConnection $db, $clubId) {
		$result = $db->executeQuery("SELECT user_id FROM ". $websoccer->getConfig('db_prefix') ."_verein WHERE id = '". (int) $clubId ."' LIMIT 1");
		$row = $result->fetch_assoc();
		$result->free();
		return isset($row['user_id']) ? (int) $row['user_id'] : 0;
	}

	private static function getTeamSalarySum(WebSoccer $websoccer, DbConnection $db, $teamId) {
		$result = $db->executeQuery("SELECT COALESCE(SUM(vertrag_gehalt), 0) AS salary_sum FROM ". $websoccer->getConfig('db_prefix') ."_spieler WHERE verein_id = '". (int) $teamId ."'");
		$row = $result->fetch_assoc();
		$result->free();
		return (int) $row['salary_sum'];
	}

	private static function getCommittedLeadingBids(WebSoccer $websoccer, DbConnection $db, $teamId, $excludePlayerId) {
		$result = $db->executeQuery("SELECT COALESCE(SUM(COALESCE(abloese,0)) + SUM(handgeld), 0) AS committed
				FROM ". $websoccer->getConfig('db_prefix') ."_transfer_angebot
				WHERE verein_id = '". (int) $teamId ."' AND ishighest = '1'
				  AND spieler_id <> '". (int) $excludePlayerId ."'");
		$row = $result->fetch_assoc();
		$result->free();
		return (int) $row['committed'];
	}


    private static function getComputerControlledTeams(WebSoccer $websoccer, DbConnection $db, $limit = 100) {
        $query = "
            SELECT id
            FROM ". $websoccer->getConfig('db_prefix') ."_verein
            WHERE (user_id IS NULL OR user_id <= '0')
              AND status = '1'
              AND nationalteam = '0'
            ORDER BY RAND()
            LIMIT ". max(1, (int) $limit);
        $result = $db->executeQuery($query);

        $teamIds = [];
        while ($team = $result->fetch_array()) {
            $teamIds[] = $team['id'];
        }
        $result->free();
        return $teamIds;
    }

    private static function getComputerControlledTeamsForLoans(WebSoccer $websoccer, DbConnection $db) {
        $query = "
            SELECT id
            FROM ". $websoccer->getConfig('db_prefix') ."_verein
            WHERE (user_id IS NULL OR user_id <= '0')
              AND status = '1'
              AND nationalteam = '0'
            ORDER BY RAND()";
        $result = $db->executeQuery($query);

        $teamIds = array();
        while ($team = $result->fetch_array()) {
            $teamIds[] = $team['id'];
        }
        $result->free();
        return $teamIds;
    }

    private static function getTeamBudget(WebSoccer $websoccer, DbConnection $db, $teamId) {

        $sqlStr = "SELECT finanz_budget
                    FROM ". $websoccer->getConfig("db_prefix") ."_verein
                    WHERE id='$teamId'";
        $result = $db->executeQuery($sqlStr);
        $budget = $result->fetch_array();
        $result->free();

        // CM23 2026-09-28: transfer fees and finanz_budget use the same unit.
        // The former factor 100 gave CPU clubs a hundredfold budget compared to users.
        return (int) $budget['finanz_budget'];

    }

    private static function getTeamOfferCount(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $sqlStr = "SELECT COUNT(*) AS offer_count
                    FROM ". $websoccer->getConfig("db_prefix") ."_transfer_angebot
                    WHERE verein_id='". (int) $teamId ."'
                      AND (user_id IS NULL OR user_id <= 0)";
        $result = $db->executeQuery($sqlStr);
        $offers = $result->fetch_assoc();
        $result->free();

        return (int) $offers['offer_count'];
    }

    private static function hasComputerOfferForPlayer(WebSoccer $websoccer, DbConnection $db, $teamId, $playerId) {
        $query = "SELECT id FROM ". $websoccer->getConfig('db_prefix') ."_transfer_angebot
                  WHERE verein_id='". (int) $teamId ."'
                    AND spieler_id='". (int) $playerId ."'
                    AND (user_id IS NULL OR user_id <= 0)
                  LIMIT 1";
        $result = $db->executeQuery($query);
        $row = $result->fetch_assoc();
        $result->free();
        return isset($row['id']);
    }

    private static function getTeamSquad(WebSoccer $websoccer, DbConnection $db, $teamId) {

        $squad = [];

        $sqlStr = "SELECT id, position, w_technik, w_staerke, w_kondition, w_frische, transfer_blocked_until
                    FROM ". $websoccer->getConfig("db_prefix") ."_spieler
                    WHERE verein_id = '$teamId' AND status = '1'";
        $result = $db->executeQuery($sqlStr);
        //while ($player = $result->fetch_array())
        while ($player = $result->fetch_assoc()) {
            $squad[] = $player;
        }
        $result->free();

        return $squad;
    }

    private static function getPlayersOnTransferMarket(WebSoccer $websoccer, DbConnection $db) {

        $players = [];

        $query = "
            SELECT * FROM ". $websoccer->getConfig('db_prefix') ."_spieler
            WHERE transfermarkt = '1'
              AND transfer_ende > '". (int) $websoccer->getNowAsTimestamp() ."'
              AND transfer_blocked_until <= '". (int) $websoccer->getNowAsTimestamp() ."'";
        $result = $db->executeQuery($query);

        while ($player = $result->fetch_assoc()) {
            $players[] = $player;
        }
        return $players;
    }

    private static function getNumberOfPlayersOnTL(WebSoccer $websoccer, DbConnection $db) {

        $query = "SELECT COUNT(*) AS onTL
                    FROM ". $websoccer->getConfig('db_prefix') ."_spieler
                    WHERE transfermarkt = 1";
        $result = $db->executeQuery($query);
        $tl = $result->fetch_assoc();
        $result->free();

        return $tl['onTL'];
    }

    private static function getNumberOfPlayers(WebSoccer $websoccer, DbConnection $db) {

        $query = "
            SELECT COUNT(*) AS players
            FROM ". $websoccer->getConfig('db_prefix') ."_spieler
            WHERE status='1'";
        $result = $db->executeQuery($query);
        $players = $result->fetch_assoc();
        $result->free();

        return $players['players'];
    }

    private static function calculateAverageStrength($squad) {
        $totalStrength = 0;
        $count = 0;
        foreach ($squad as $player) {
            $totalStrength += ($player['w_technik'] + $player['w_staerke'] + $player['w_kondition'] + $player['w_frische']) / 4;
            $count++;
        }
        return $count > 0 ? $totalStrength / $count : 0;
    }

    private static function calculatePlayerStrengthX($player) {
        return ($player['w_technik'] + $player['w_staerke'] + $player['w_kondition'] + $player['w_frische']) / 4;
    }

    private static function isStrengthWithinRange($playerStrength, $teamStrength) {
        $lowerBound = $teamStrength * 0.75;
        $upperBound = $teamStrength * 1.30;
        return $playerStrength >= $lowerBound && $playerStrength <= $upperBound;
    }

    private static function calculateBidAmount($player, $traitNeedScore = 0) {
        $range = self::getComputerBidRange($player, $traitNeedScore);
        if ($range === null) {
            return 0;
        }
        return self::randomMoneyInRange($range['min'], $range['max']);
    }

    /**
     * Range a CPU club is willing to pay as transfer fee, or null if the seller's
     * minimum bid is above that range.
     */
    private static function getComputerBidRange($player, $traitNeedScore = 0) {

        $marketValue = isset($player['marktwert']) ? (float) $player['marktwert'] : 0;
        $minimumBid = isset($player['transfer_mindestgebot']) ? (float) $player['transfer_mindestgebot'] : 0;

        if ($marketValue <= 0) {
            return ($minimumBid > 0) ? array('min' => $minimumBid, 'max' => $minimumBid) : null;
        }

        $range = self::getComputerMarketValueRange($marketValue);

        $traitNeedScore = max(0, min(12, (int) $traitNeedScore));
        if ($traitNeedScore > 0) {
            // Traits already increase the market value in Phase 2. Phase 4 only widens
            // the CPU willingness slightly for players who solve a concrete squad need.
            $range['max'] = $range['max'] * (1 + min(0.10, $traitNeedScore * 0.0125));
        }
        // CM23 Task 1209: Stil-Passung / Philosophie (max. +10 %)
        $range['max'] = $range['max'] * (1 + self::$_bidStyleBonus);

        // Never let a CPU bid become silly. If the seller's minimum bid is above
        // the maximum accepted CPU range, the computer club simply skips the player.
        if ($minimumBid > $range['max']) {
            return null;
        }

        $minOffer = max($range['min'], $minimumBid);
        $maxOffer = $range['max'];

        if ($minOffer > $maxOffer) {
            return null;
        }

        return array('min' => $minOffer, 'max' => $maxOffer);
    }

    /**
     * CM23 Task 1208: CPU-Wirtschaft im Modus live?
     */
    private static function isEconomyLive(WebSoccer $websoccer) {
        return class_exists('ComputerEconomyManagerService') && ComputerEconomyManagerService::isLive($websoccer);
    }

    /**
     * CM23 Task 1208: price range in mode live. Maximum = market value x factor (urgency 0..3, strategy),
     * plus the trait bonus of phase 4 (max. +10 %). Minimum = 80 % of the maximum, at least the minimum bid.
     */
    private static function getLiveComputerBidRange(WebSoccer $websoccer, DbConnection $db, $teamId, $player, $traitNeedScore, $urgency) {
        $marketValue = isset($player['marktwert']) ? (float) $player['marktwert'] : 0;
        $minimumBid = isset($player['transfer_mindestgebot']) ? (float) $player['transfer_mindestgebot'] : 0;
        if ($marketValue <= 0) {
            return ($minimumBid > 0) ? array('min' => $minimumBid, 'max' => $minimumBid) : null;
        }
        $max = $marketValue * ComputerEconomyManagerService::getMaxPriceFactor($websoccer, $db, $teamId, $urgency);
        $traitNeedScore = max(0, min(12, (int) $traitNeedScore));
        if ($traitNeedScore > 0) {
            $max = $max * (1 + min(0.10, $traitNeedScore * 0.0125));
        }
        // CM23 Task 1209: Stil-Passung / Philosophie (max. +10 %)
        $max = $max * (1 + self::$_bidStyleBonus);
        if ($minimumBid > $max) {
            return null;
        }
        $min = max($max * 0.8, $minimumBid);
        return array('min' => $min, 'max' => $max);
    }

    /**
     * CM23 Task 1208: urgency of a market player for the squad. 3 = position empty, 2 = position below its
     * depth target, 1 = clearly stronger than the squad average, 0 = opportunity.
     */
    private static function getTransferUrgency($player, $positionsCount, $transferNeeds, $teamStrength, $playerStrength) {
        $position = isset($player['position']) ? $player['position'] : '';
        $starting = self::getStartingTargets();
        $count = isset($positionsCount[$position]) ? (int) $positionsCount[$position] : 0;
        if ($count == 0 || (isset($starting[$position]) && $count < (int) $starting[$position])) {
            return 3;
        }
        if (in_array($position, $transferNeeds)) {
            return 2;
        }
        if ($playerStrength > $teamStrength + 2) {
            return 1;
        }
        return 0;
    }

    /**
     * CM23 Task 1208: puts a player on the transfer list with a minimum bid (CPU sales of the economy).
     */
    public static function listPlayerWithMinimumBid(WebSoccer $websoccer, DbConnection $db, $playerId, $minimumBid) {
        $db->queryUpdate(array('transfer_mindestgebot' => max(0, (int) $minimumBid)),
            $websoccer->getConfig('db_prefix') . '_spieler', 'id = %d', (int) $playerId);
        self::listPlayerForTransfer($websoccer, $db, (int) $playerId);
    }

    // ---------------------------------------------------------------- CM23 Task 1209

    const STYLE_FIT_POOR = -8;
    const STYLE_FIT_GOOD = 3;
    private static $_teamDepthTargets = null;
    private static $_teamStartingTargets = null;
    private static $_bidStyleBonus = 0;
    private static $_styleBaselines = null;

    /**
     * Depth (2 per starter) and starting targets per broad position from the club's formation.
     */
    private static function setTeamTargets(WebSoccer $websoccer, DbConnection $db, $teamId) {
        self::$_teamDepthTargets = null;
        self::$_teamStartingTargets = null;
        if (!class_exists('ComputerFormationTransferStrategyDataService')) {
            return;
        }
        try {
            $targets = ComputerFormationTransferStrategyDataService::getBroadTargetsForTeam($websoccer, $db, $teamId);
            self::$_teamDepthTargets = $targets['depth'];
            self::$_teamStartingTargets = $targets['starting'];
        } catch (Exception $e) {
            self::$_teamDepthTargets = null;
            self::$_teamStartingTargets = null;
        }
    }

    private static function resetTeamTargets() {
        self::$_teamDepthTargets = null;
        self::$_teamStartingTargets = null;
    }

    private static function getStartingTargets() {
        if (is_array(self::$_teamStartingTargets)) {
            return self::$_teamStartingTargets;
        }
        return array('Torwart' => 1, 'Abwehr' => 4, 'Mittelfeld' => 4, 'Sturm' => 2);
    }

    /**
     * Lower strength limit by urgency: 3 (starting XI gap) = no limit, 2 (below depth) = 65 %, otherwise 75 %.
     * Upper limit stays at 130 % of the squad average.
     */
    private static function isStrengthAcceptable($playerStrength, $teamStrength, $urgency) {
        if ($teamStrength <= 0) {
            return true;
        }
        $lower = ((int) $urgency >= 3) ? 0 : (((int) $urgency == 2) ? 0.65 : 0.75);
        return $playerStrength >= $teamStrength * $lower && $playerStrength <= $teamStrength * 1.30;
    }

    /**
     * Used by the formation layer: extra willingness to pay for the next placeFairComputerBid() call.
     */
    public static function setBidStyleBonus($bonus) {
        self::$_bidStyleBonus = max(0, min(0.10, (float) $bonus));
    }

    public static function getTeamTacticalStyle(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $result = $db->executeQuery("SELECT tactical_style FROM " . $websoccer->getConfig('db_prefix') . "_verein WHERE id = " . (int) $teamId);
        $row = $result->fetch_assoc();
        $result->free();
        $style = $row ? strtolower(trim((string) $row['tactical_style'])) : '';
        return strlen($style) ? $style : 'balanced';
    }

    public static function getTeamCpuStrategy(WebSoccer $websoccer, DbConnection $db, $teamId) {
        try {
            $result = $db->executeQuery("SELECT cpu_strategy FROM " . $websoccer->getConfig('db_prefix') . "_verein WHERE id = " . (int) $teamId);
            $row = $result->fetch_assoc();
            $result->free();
            return $row ? (string) $row['cpu_strategy'] : '';
        } catch (Exception $e) {
            return '';
        }
    }

    /**
     * Attribute weights per tactical style (balanced = no preference).
     */
    private static function getStyleWeights($style) {
        $weights = array(
            'pressing' => array('w_pace' => 0.4, 'w_tackling' => 0.3, 'w_influence' => 0.3),
            'possession' => array('w_passing' => 0.4, 'w_creativity' => 0.35, 'w_technik' => 0.25),
            'defensive' => array('w_tackling' => 0.45, 'w_heading' => 0.35, 'w_staerke' => 0.2),
            'physical' => array('w_staerke' => 0.45, 'w_heading' => 0.35, 'w_tackling' => 0.2),
            'counterattack' => array('w_pace' => 0.5, 'w_shooting' => 0.3, 'w_passing' => 0.2)
        );
        return isset($weights[$style]) ? $weights[$style] : null;
    }

    /**
     * Average of each style attribute per broad position over all active players (once per request).
     */
    private static function getStyleBaselines(WebSoccer $websoccer, DbConnection $db) {
        if (self::$_styleBaselines !== null) {
            return self::$_styleBaselines;
        }
        self::$_styleBaselines = array();
        $result = $db->executeQuery("SELECT position, AVG(w_pace) AS w_pace, AVG(w_tackling) AS w_tackling, AVG(w_influence) AS w_influence,
                AVG(w_passing) AS w_passing, AVG(w_creativity) AS w_creativity, AVG(w_technik) AS w_technik, AVG(w_heading) AS w_heading,
                AVG(w_staerke) AS w_staerke, AVG(w_shooting) AS w_shooting
            FROM " . $websoccer->getConfig('db_prefix') . "_spieler WHERE status = '1' GROUP BY position");
        while ($row = $result->fetch_assoc()) {
            self::$_styleBaselines[$row['position']] = $row;
        }
        $result->free();
        return self::$_styleBaselines;
    }

    /**
     * Style fit -15..+15: weighted style attributes of the player minus the average of his position.
     * 0 for "balanced" or missing data.
     */
    public static function getStyleFit(WebSoccer $websoccer, DbConnection $db, $style, $player) {
        $weights = self::getStyleWeights($style);
        if ($weights === null) {
            return 0;
        }
        $baselines = self::getStyleBaselines($websoccer, $db);
        $position = isset($player['position']) ? $player['position'] : '';
        if (!isset($baselines[$position])) {
            return 0;
        }
        $delta = 0;
        foreach ($weights as $attribute => $weight) {
            if (!isset($player[$attribute])) {
                return 0;
            }
            $delta += $weight * ((float) $player[$attribute] - (float) $baselines[$position][$attribute]);
        }
        return (int) round(max(-15, min(15, $delta)));
    }

    /**
     * Extra willingness to pay (0..0.10): good style fit up to +10 %, training club +5 % for players up to 23.
     */
    private static function getStyleBonus($styleFit, $strategy, $player) {
        $bonus = ((int) $styleFit >= self::STYLE_FIT_GOOD) ? min(0.10, (int) $styleFit * 0.01) : 0;
        if ($strategy == 'ausbildung' && self::getPlayerAge($player) > 0 && self::getPlayerAge($player) <= 23) {
            $bonus += 0.05;
        }
        return min(0.10, $bonus);
    }

    private static function getPlayerAge($player) {
        if (empty($player['geburtstag']) || $player['geburtstag'] == '0000-00-00') {
            return isset($player['age']) ? (int) $player['age'] : 0;
        }
        $birth = strtotime($player['geburtstag']);
        return $birth ? (int) floor((time() - $birth) / (365.25 * 86400)) : 0;
    }

    /**
     * Club strategy of the economy (mode live): training club skips players over 29, saving clubs only take
     * free agents (no transfer fee), unless the position is urgent (2 or 3). Returns '' or the skip reason.
     */
    private static function checkStrategyPhilosophy($strategy, $player, $urgency) {
        if ($strategy === '' || (int) $urgency >= 2) {
            return '';
        }
        if ($strategy == 'ausbildung' && self::getPlayerAge($player) > 29) {
            return 'skip_philosophy_age';
        }
        if ($strategy == 'sparkurs' && (int) $player['verein_id'] > 0) {
            return 'skip_philosophy_saving';
        }
        return '';
    }

    /**
     * Fills a broad position below the starting XI need from the own youth team, if there is neither a new bid
     * of this run nor a running own offer for a player of that position.
     */
    private static function fillStartingGapsFromYouth(WebSoccer $websoccer, DbConnection $db, $teamId, $positionsCount, $biddedPositions) {
        if (!class_exists('ComputerYouthTeamsDataService')) {
            return;
        }
        $starting = self::getStartingTargets();
        $prefix = $websoccer->getConfig('db_prefix');
        foreach ($starting as $position => $need) {
            $count = isset($positionsCount[$position]) ? (int) $positionsCount[$position] : 0;
            if ($count >= (int) $need || isset($biddedPositions[$position])) {
                continue;
            }
            $result = $db->executeQuery("SELECT COUNT(*) AS cnt FROM {$prefix}_transfer_angebot AS A
                INNER JOIN {$prefix}_spieler AS S ON S.id = A.spieler_id
                WHERE A.verein_id = " . (int) $teamId . " AND S.position = '" . $db->connection->real_escape_string($position) . "'");
            $row = $result->fetch_assoc();
            $result->free();
            if ((int) $row['cnt'] > 0) {
                continue;
            }
            try {
                if (ComputerYouthTeamsDataService::promoteBestYouthPlayerForPosition($websoccer, $db, $teamId, $position)) {
                    echo "[CPU squad] team " . (int) $teamId . " promoted a youth player for " . $position . "\n";
                }
            } catch (Exception $e) {
                error_log('[ComputerTransfers] Jugend-Befoerderung Verein ' . (int) $teamId . ': ' . $e->getMessage());
            }
        }
    }

    private static function getComputerMarketValueRange($marketValue) {
        $exceptionalCase = (rand(1, 100) <= self::CPU_MARKET_VALUE_EXCEPTION_CHANCE);

        $minRatio = $exceptionalCase ? self::CPU_MARKET_VALUE_EXCEPTION_MIN_RATIO : self::CPU_MARKET_VALUE_MIN_RATIO;
        $maxRatio = $exceptionalCase ? self::CPU_MARKET_VALUE_EXCEPTION_MAX_RATIO : self::CPU_MARKET_VALUE_MAX_RATIO;

        return array(
            'min' => max(0, (float) $marketValue * $minRatio),
            'max' => max(0, (float) $marketValue * $maxRatio)
        );
    }

    private static function randomMoneyInRange($minAmount, $maxAmount) {
        $min = (int) ceil(max(0, $minAmount) / 100);
        $max = (int) floor(max(0, $maxAmount) / 100);

        if ($max < $min) {
            return self::roundMoney($minAmount);
        }

        return (float) (rand($min, $max) * 100);
    }

    private static function roundMoney($amount) {
        return (float) (round(max(0, (float) $amount) / 100) * 100);
    }

    private static function calculateSalary($player) {

        //salary
        $baseSalary = $player['vertrag_gehalt'];
        $adjustSalary = $baseSalary * (rand(-10, 10) / 100);

        return $baseSalary + $adjustSalary;
    }

    private static function calculateGoal($player) {

        //goal prime
        $baseGoal = $player['vertrag_torpraemie'];
        $adjustGoal = $baseGoal * (rand(-10, 10) / 100);

        return $baseGoal + $adjustGoal;
    }

    private static function manageTransferList(WebSoccer $websoccer, DbConnection $db, $teamId, $squad) {
        $positionsCount = self::countPositions($squad);
        $traitNeeds = self::getTraitNeedsForTeam($websoccer, $db, $teamId);
        $currentTransferList = self::getTeamTransferList($websoccer, $db, $teamId);

        if (count($currentTransferList) >= 3) return;

        $transferCandidates = [];
        foreach ($squad as $player) {
            if (isset($player['transfer_blocked_until'])
                    && (int) $player['transfer_blocked_until'] > $websoccer->getNowAsTimestamp()) {
                continue;
            }
            if (self::canListPlayerForTransfer($player, $positionsCount, $traitNeeds, $websoccer, $db)) {
                $transferCandidates[] = $player;
            }
        }

        shuffle($transferCandidates);
        foreach ($transferCandidates as $player) {
            if (count($currentTransferList) >= 3) break;
            self::listPlayerForTransfer($websoccer, $db, $player['id']);
            $currentTransferList[] = $player;
        }
    }

    private static function countPositions($squad) {
        $counts = [
            'Torwart' => 0,
            'Abwehr' => 0,
            'Mittelfeld' => 0,
            'Sturm' => 0
        ];
        foreach ($squad as $player) {
            if (isset($counts[$player['position']])) {
                $counts[$player['position']]++;
            }
        }
        return $counts;
    }

    private static function canListPlayerForTransfer($player, $positionsCount, $traitNeeds = array(), WebSoccer $websoccer = null, DbConnection $db = null) {
        $position = $player['position'];
        $targets = self::getSquadDepthTargets();
        if (!isset($targets[$position]) || !isset($positionsCount[$position]) || $positionsCount[$position] <= $targets[$position]) {
            return false;
        }

        // Do not list one of the few specialists if the squad planner says this trait is missing.
        if ($websoccer && $db && self::scorePlayerForTraitNeeds($websoccer, $db, $player, $traitNeeds) > 0) {
            return false;
        }
        return true;
    }

    private static function getTeamTransferList(WebSoccer $websoccer, DbConnection $db, $teamId) {

        $transferList = [];

        $query = "
            SELECT id, position
            FROM ". $websoccer->getConfig('db_prefix') ."_spieler
            WHERE verein_id ='$teamId' AND transfermarkt = 1";
        $result = $db->executeQuery($query);
        while ($player = $result->fetch_assoc()) {
            $transferList[] = $player;
        }
        return $transferList;
    }

    private static function listPlayerForTransfer(WebSoccer $websoccer, DbConnection $db, $playerId) {

        if (TransferBlockadeDataService::isBlocked($websoccer, $db, $playerId)) {
            return;
        }

        if (
            PlayerPrecontractDataService::getOpenOfferCount($websoccer, $db, (int) $playerId) > 0
            || PlayerPrecontractDataService::hasAcceptedAgreement($websoccer, $db, (int) $playerId)
        ) {
            return;
        }

        $transfermarket_duration_days = $websoccer->getConfig("transfermarket_duration_days");

        $transfer_start = $websoccer->getNowAsTimestamp();
        $transfer_ende = $websoccer->getNowAsTimestamp() + ($transfermarket_duration_days * 24 * 60 * 60);

        $updStr = "UPDATE ". $websoccer->getConfig('db_prefix') . "_spieler
                    SET transfermarkt='1', transfer_start='".$transfer_start."',
                            transfer_ende='".$transfer_ende."'
                    WHERE id='$playerId'";
        $db->executeQuery($updStr);

        echo"--- ON TL: ". $playerId ."\n";

		/* check if player on watchlist
		 *
		 */
		$watchList = array();

		$query = "SELECT * FROM ". $websoccer->getConfig('db_prefix') ."_watchlist
				  WHERE spieler_id ='$playerId'";
		$result = $db->executeQuery($query);

		while ($player = $result->fetch_assoc()) {
			$watchList[] = $player;
		}

		if (!empty($watchList)) {
			foreach ($watchList as $watch) {
				// Notify user that player is on transfer list
				// Watchlist: id, spieler_id, verein_id
				$playerData = PlayersDataService::getPlayerById($websoccer, $db, $playerId);
				$playerName = $playerData['player_firstname'] ." ". $playerData['player_lastname'];
				$userData = TeamsDataService::getTeamById($websoccer, $db, $watch['verein_id']);

				NotificationsDataService::createNotification(
					$websoccer, $db, $userData['team_user_id'], 'player_on_watchlist_notification', array('player' => $playerName), '', '');
			}
		}

    }


    private static function manageLendingList(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $squad = self::getLoanRelevantTeamSquad($websoccer, $db, $teamId);
        if (count($squad) <= self::MIN_SQUAD_SIZE_AFTER_LENDING) {
            return;
        }

        $maxLoanOffers = max(1, self::getOptionalConfigInt($websoccer, 'lending_cpu_max_players_on_loan_list', self::MAX_LENDING_OFFERS_PER_TEAM));
        $currentLoanOffers = self::getTeamLendingOfferCount($websoccer, $db, $teamId);
        if ($currentLoanOffers >= $maxLoanOffers) {
            return;
        }

        $positionsCount = self::countPositions($squad);
        $profile = self::getLoanProfile($websoccer, $db, $teamId, $squad);
        $candidates = array();
        foreach ($squad as $player) {
            if (self::canOfferPlayerForLoan($websoccer, $db, $player, $positionsCount)) {
                $player['loan_score'] = self::scoreLoanOfferCandidate($player, $profile);
                $candidates[] = $player;
            }
        }

        usort($candidates, function($a, $b) {
            if ($a['loan_score'] == $b['loan_score']) {
                return 0;
            }
            return ($a['loan_score'] > $b['loan_score']) ? -1 : 1;
        });

        foreach ($candidates as $player) {
            if ($currentLoanOffers >= $maxLoanOffers) {
                break;
            }
            if ($player['loan_score'] < 25) {
                continue;
            }

            self::markPlayerForLoan($websoccer, $db, $teamId, $player, $profile);
            $currentLoanOffers++;
        }
    }

    private static function borrowLendablePlayer(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $maxOpenRequests = max(1, self::getOptionalConfigInt($websoccer, 'lending_cpu_max_open_requests_per_team', 3));
        if (self::getOpenComputerLoanRequestCount($websoccer, $db, $teamId) >= $maxOpenRequests) {
            return;
        }

        if (self::getBorrowedPlayersCount($websoccer, $db, $teamId) >= self::MAX_BORROWED_PLAYERS_PER_TEAM) {
            return;
        }

        $squad = self::getLoanRelevantTeamSquad($websoccer, $db, $teamId);
        $positionsCount = self::countPositions($squad);
        $needs = self::getPositionNeeds($positionsCount);
        $traitNeeds = self::getTraitNeedsForTeam($websoccer, $db, $teamId);

        // Hard upper limit only: never grow the squad beyond this via loans.
        // Needs are evaluated first, so a full but unbalanced squad (default squads have
        // 23 players = MAX_SQUAD_SIZE) can still borrow. Previously the check
        // count($squad) >= MAX_SQUAD_SIZE blocked every loan and user clubs never
        // received any loan requests.
        $maxSquadSizeBeforeBorrowing = max(
            self::MIN_SQUAD_SIZE_BEFORE_BORROWING + 1,
            self::getOptionalConfigInt($websoccer, 'lending_cpu_max_squad_size_before_borrowing', self::MAX_SQUAD_SIZE_BEFORE_BORROWING)
        );
        if (count($squad) >= $maxSquadSizeBeforeBorrowing) {
            return;
        }

        // A reasonably full squad only borrows when a position or trait need exists.
        if (count($squad) >= self::MIN_SQUAD_SIZE_BEFORE_BORROWING && count($needs) == 0 && !count($traitNeeds)) {
            return;
        }

        $budget = self::getTeamBudgetRaw($websoccer, $db, $teamId);
        if ($budget <= 0) {
            return;
        }

        $teamStrength = self::calculateAverageStrength($squad);
        $candidates = self::getLendablePlayersForComputerTeam($websoccer, $db, $teamId, $needs);
        foreach ($candidates as $index => $candidate) {
            $candidates[$index]['cpu_trait_need_score'] = self::scorePlayerForTraitNeeds($websoccer, $db, $candidate, $traitNeeds);
        }
        usort($candidates, array('ComputerTransfersDataService', 'sortByCpuTraitNeedScore'));
        foreach ($candidates as $player) {
            if (!self::computerLoanStrengthFits($teamStrength, $player)) {
                continue;
            }

            $maxMatches = min((int) $websoccer->getConfig('lending_matches_max'), (int) $player['vertrag_spiele'] - 1);
            $minMatches = (int) $websoccer->getConfig('lending_matches_min');
            if ($maxMatches < $minMatches) {
                continue;
            }

            $offer = LoanDataService::getOfferByPlayerId($websoccer, $db, $player['id']);
            $salaryShare = isset($offer['salary_share_percent']) ? LoanDataService::normalizeSalaryShare($offer['salary_share_percent']) : 100;
            $optionType = isset($offer['option_type']) ? LoanDataService::normalizeOptionType($offer['option_type']) : LoanDataService::OPTION_NONE;
            $buyFee = isset($offer['buy_fee']) ? (int) $offer['buy_fee'] : 0;

            $matches = rand($minMatches, $maxMatches);
            $totalFee = $matches * (int) $player['lending_fee'];
            $salaryPart = (int) round((int) $player['vertrag_gehalt'] * $salaryShare / 100);
            $minimumRequiredBudget = $totalFee + (5 * $salaryPart);
            if ($optionType == LoanDataService::OPTION_OBLIGATION) {
                $minimumRequiredBudget += $buyFee;
            }
            if ($budget < $minimumRequiredBudget) {
                continue;
            }

            if ((int) $player['lender_user_id'] > 0) {
                self::createComputerLoanRequest($websoccer, $db, $teamId, $player, $matches, $salaryShare, $optionType, $buyFee);
            } else {
                self::executeComputerLoan($websoccer, $db, $teamId, $player, $matches, $totalFee, $salaryShare, $optionType, $buyFee);
            }
            break;
        }
    }

    private static function expireOldComputerLoanOffers(WebSoccer $websoccer, DbConnection $db) {
        $durationDays = self::getOptionalConfigInt($websoccer, 'lending_cpu_offer_duration_days', self::CPU_LOAN_OFFER_DURATION_DAYS);
        $dbPrefix = $websoccer->getConfig('db_prefix');

        // Old CPU loan-list entries without a matching tracked offer cannot be dated reliably.
        // Remove these one time instead of leaving permanent legacy listings behind.
        $orphanQuery = "SELECT P.id
                        FROM ". $dbPrefix ."_spieler AS P
                        INNER JOIN ". $dbPrefix ."_verein AS V ON V.id = P.verein_id
                        LEFT JOIN ". $dbPrefix ."_loan_offer AS O
                          ON O.player_id = P.id AND O.status = 'open' AND O.created_by_computer = '1'
                        WHERE P.lending_fee > 0
                          AND (P.lending_owner_id IS NULL OR P.lending_owner_id = 0)
                          AND (V.user_id IS NULL OR V.user_id <= 0)
                          AND O.id IS NULL";
        $orphanResult = $db->executeQuery($orphanQuery);
        $orphanIds = array();
        while ($orphan = $orphanResult->fetch_assoc()) {
            $orphanIds[] = (int) $orphan['id'];
        }
        $orphanResult->free();
        if (count($orphanIds)) {
            $db->executeQuery("UPDATE ". $dbPrefix ."_spieler SET lending_fee = 0 WHERE id IN (". implode(',', $orphanIds) .")");
        }

        if ($durationDays <= 0) {
            return;
        }

        $threshold = $websoccer->getNowAsTimestamp() - ($durationDays * 24 * 60 * 60);
        $query = "
            SELECT O.id AS offer_id, O.player_id
            FROM ". $dbPrefix ."_loan_offer AS O
            INNER JOIN ". $dbPrefix ."_spieler AS P ON P.id = O.player_id
            INNER JOIN ". $dbPrefix ."_verein AS V ON V.id = O.lender_team_id
            WHERE O.status = 'open'
              AND O.created_by_computer = '1'
              AND (O.created_date <= 0 OR O.created_date <= '". (int) $threshold ."')
              AND P.verein_id = O.lender_team_id
              AND P.lending_fee > 0
              AND (P.lending_owner_id IS NULL OR P.lending_owner_id = 0)
              AND (V.user_id IS NULL OR V.user_id <= 0)
              AND NOT EXISTS (
                  SELECT 1
                  FROM ". $dbPrefix ."_loan_request AS R
                  WHERE R.player_id = O.player_id
                    AND R.status = 'open'
              )";
        $result = $db->executeQuery($query);

        $expired = array();
        while ($row = $result->fetch_assoc()) {
            $expired[] = $row;
        }
        $result->free();

        foreach ($expired as $row) {
            $playerId = (int) $row['player_id'];
            $offerId = (int) $row['offer_id'];

            $db->queryUpdate(
                array('lending_fee' => 0),
                $dbPrefix . '_spieler',
                "id = %d AND lending_fee > 0 AND (lending_owner_id IS NULL OR lending_owner_id = 0)",
                $playerId
            );
            $db->queryUpdate(
                array('status' => 'expired'),
                $dbPrefix . '_loan_offer',
                "id = %d AND status = 'open' AND created_by_computer = '1'",
                $offerId
            );
            if (class_exists('LoanRequestDataService')) {
                LoanRequestDataService::expireOpenRequestsForPlayer($websoccer, $db, $playerId);
            }

            echo "--- LOAN OFFER EXPIRED: ". $playerId ."\n";
        }
    }

    private static function enforceComputerLoanListingLimit(WebSoccer $websoccer, DbConnection $db) {
        $maxOffers = max(1, self::getOptionalConfigInt($websoccer, 'lending_cpu_max_players_on_loan_list', self::MAX_LENDING_OFFERS_PER_TEAM));
        $prefix = $websoccer->getConfig('db_prefix');
        $query = "SELECT O.lender_team_id
                  FROM ". $prefix ."_loan_offer AS O
                  INNER JOIN ". $prefix ."_verein AS V ON V.id = O.lender_team_id
                  WHERE O.status = 'open'
                    AND O.created_by_computer = '1'
                    AND (V.user_id IS NULL OR V.user_id <= 0)
                  GROUP BY O.lender_team_id
                  HAVING COUNT(*) > ". $maxOffers;
        $result = $db->executeQuery($query);
        $teamIds = array();
        while ($row = $result->fetch_assoc()) {
            $teamIds[] = (int) $row['lender_team_id'];
        }
        $result->free();

        foreach ($teamIds as $teamId) {
            $offerQuery = "SELECT id, player_id
                           FROM ". $prefix ."_loan_offer
                           WHERE lender_team_id = '". $teamId ."'
                             AND status = 'open'
                             AND created_by_computer = '1'
                           ORDER BY created_date DESC, id DESC";
            $offers = $db->executeQuery($offerQuery);
            $position = 0;
            while ($offer = $offers->fetch_assoc()) {
                $position++;
                if ($position <= $maxOffers) {
                    continue;
                }
                $offerId = (int) $offer['id'];
                $playerId = (int) $offer['player_id'];
                $db->queryUpdate(
                    array('status' => 'expired'),
                    $prefix . '_loan_offer',
                    "id = %d AND status = 'open' AND created_by_computer = '1'",
                    $offerId
                );
                $db->queryUpdate(
                    array('lending_fee' => 0),
                    $prefix . '_spieler',
                    "id = %d AND verein_id = %d AND (lending_owner_id IS NULL OR lending_owner_id = 0)",
                    array($playerId, $teamId)
                );
                if (class_exists('LoanRequestDataService')) {
                    LoanRequestDataService::expireOpenRequestsForPlayer($websoccer, $db, $playerId);
                }
            }
            $offers->free();
        }
    }

    private static function expireOldComputerLoanRequests(WebSoccer $websoccer, DbConnection $db) {
        if (!class_exists('LoanRequestDataService')) {
            return;
        }

        $dbPrefix = $websoccer->getConfig('db_prefix');
        $db->queryUpdate(
            array(
                'status' => LoanRequestDataService::STATUS_EXPIRED,
                'answered_date' => $websoccer->getNowAsTimestamp()
            ),
            $dbPrefix . '_loan_request',
            "status = 'open' AND player_id IN (
                SELECT P.id
                FROM ". $dbPrefix ."_spieler AS P
                WHERE P.verein_id <> ". $dbPrefix ."_loan_request.lender_team_id
                   OR P.lending_fee <= 0
                   OR (P.lending_owner_id IS NOT NULL AND P.lending_owner_id > 0)
            )",
            array()
        );

        $expiryDays = self::getOptionalConfigInt($websoccer, 'lending_cpu_request_expiry_days', self::CPU_LOAN_REQUEST_EXPIRY_DAYS);
        if ($expiryDays <= 0) {
            return;
        }

        $threshold = $websoccer->getNowAsTimestamp() - ($expiryDays * 24 * 60 * 60);
        $db->queryUpdate(
            array(
                'status' => LoanRequestDataService::STATUS_EXPIRED,
                'answered_date' => $websoccer->getNowAsTimestamp()
            ),
            $websoccer->getConfig('db_prefix') . '_loan_request',
            "status = 'open' AND created_by_computer = '1' AND created_date > 0 AND created_date <= %d",
            (int) $threshold
        );
    }

    private static function getOpenComputerLoanRequestCount(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $query = "SELECT COUNT(*) AS request_count
                  FROM ". $websoccer->getConfig('db_prefix') ."_loan_request
                  WHERE borrower_team_id = '". (int) $teamId ."'
                    AND status = 'open'
                    AND created_by_computer = '1'";
        $result = $db->executeQuery($query);
        $row = $result->fetch_assoc();
        $result->free();

        return isset($row['request_count']) ? (int) $row['request_count'] : 0;
    }

    private static function hasRecentComputerLoanOffer(WebSoccer $websoccer, DbConnection $db, $playerId) {
        $cooldownDays = self::getOptionalConfigInt($websoccer, 'lending_cpu_offer_cooldown_days', self::CPU_LOAN_OFFER_COOLDOWN_DAYS);
        if ($cooldownDays <= 0) {
            return false;
        }

        $threshold = $websoccer->getNowAsTimestamp() - ($cooldownDays * 24 * 60 * 60);
        $query = "
            SELECT id
            FROM ". $websoccer->getConfig('db_prefix') ."_loan_offer
            WHERE player_id = '". (int) $playerId ."'
              AND created_by_computer = '1'
              AND created_date >= '". (int) $threshold ."'
            LIMIT 1";
        $result = $db->executeQuery($query);
        $row = $result->fetch_assoc();
        $result->free();

        return (isset($row['id']));
    }

    private static function getOptionalConfigInt(WebSoccer $websoccer, $name, $default) {
        try {
            $value = $websoccer->getConfig($name);
            if ($value === NULL || $value === '') {
                return (int) $default;
            }
            return (int) $value;
        } catch (Exception $e) {
            return (int) $default;
        }
    }

    private static function getLoanRelevantTeamSquad(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $squad = array();
        $query = "
            SELECT id, verein_id, position, age, w_talent, w_staerke, w_technik, w_kondition, w_frische, marktwert, vertrag_gehalt, vertrag_spiele,
                   lending_fee, lending_matches, lending_owner_id, transfermarkt
            FROM ". $websoccer->getConfig('db_prefix') ."_spieler
            WHERE verein_id = '". (int) $teamId ."'
              AND status = '1'";
        $result = $db->executeQuery($query);
        while ($player = $result->fetch_assoc()) {
            $squad[] = $player;
        }
        $result->free();

        return $squad;
    }

    private static function getTeamLendingOfferCount(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $query = "
            SELECT COUNT(*) AS loan_offers
            FROM ". $websoccer->getConfig('db_prefix') ."_spieler
            WHERE verein_id = '". (int) $teamId ."'
              AND status = '1'
              AND lending_fee > 0
              AND (lending_owner_id IS NULL OR lending_owner_id = 0)";
        $result = $db->executeQuery($query);
        $row = $result->fetch_assoc();
        $result->free();

        return (int) $row['loan_offers'];
    }

    private static function getBorrowedPlayersCount(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $query = "
            SELECT COUNT(*) AS borrowed_players
            FROM ". $websoccer->getConfig('db_prefix') ."_spieler
            WHERE verein_id = '". (int) $teamId ."'
              AND status = '1'
              AND lending_matches > 0
              AND lending_owner_id > 0";
        $result = $db->executeQuery($query);
        $row = $result->fetch_assoc();
        $result->free();

        return (int) $row['borrowed_players'];
    }

    private static function canOfferPlayerForLoan(WebSoccer $websoccer, DbConnection $db, $player, $positionsCount) {
        if ($player['transfermarkt'] == '1') {
            return false;
        }
        if ((int) $player['lending_fee'] > 0 || (int) $player['lending_owner_id'] > 0 || (int) $player['lending_matches'] > 0) {
            return false;
        }
        if ((int) $player['vertrag_spiele'] <= (int) $websoccer->getConfig('lending_matches_min')) {
            return false;
        }
        if (self::hasRecentComputerLoanOffer($websoccer, $db, $player['id'])) {
            return false;
        }

        $traitNeeds = self::getTraitNeedsForTeam(
            $websoccer,
            $db,
            isset($player['verein_id']) ? (int) $player['verein_id'] : 0
        );

        return self::canListPlayerForTransfer(
            $player,
            $positionsCount,
            $traitNeeds,
            $websoccer,
            $db
        );
    }

    private static function markPlayerForLoan(WebSoccer $websoccer, DbConnection $db, $teamId, $player, $profile) {
        $fee = self::calculateLendingFee($player);
        $salaryShare = self::calculateComputerLoanSalaryShare($player, $profile);
        $optionType = self::calculateComputerLoanOptionType($player, $profile);
        $buyFee = 0;

        if ($optionType != LoanDataService::OPTION_NONE) {
            $buyFee = self::calculateComputerLoanBuyFee($player);
        }

        $updStr = "UPDATE ". $websoccer->getConfig('db_prefix') . "_spieler
                    SET lending_fee = '". (int) $fee ."'
                    WHERE id = '". (int) $player['id'] ."'";
        $db->executeQuery($updStr);

        LoanDataService::saveOffer(
            $websoccer,
            $db,
            $player['id'],
            $teamId,
            $fee,
            $salaryShare,
            $optionType,
            $buyFee,
            true
        );

        echo "--- ON LOAN LIST: ". $player['id'] ."\n";
    }

    private static function calculateLendingFee($player) {
        $marketValue = max(0, (int) $player['marktwert']);
        $salary = max(0, (int) $player['vertrag_gehalt']);
        $fee = round(($marketValue * 0.01) + ($salary * 0.25));

        // Loan fees are per match, therefore not 70-115% of market value. Still,
        // cap CPU-generated fees to a sane market-value-based corridor.
        $minFee = max(1000, (int) round($marketValue * self::CPU_LOAN_FEE_MIN_MARKET_RATIO));
        $maxFee = max($minFee, (int) round($marketValue * self::CPU_LOAN_FEE_MAX_MARKET_RATIO));
        $maxFee = min($maxFee, LoanDataService::getMaxLoanFee($player));
        $fee = max($minFee, min($maxFee, $fee));

        return self::roundMoney($fee);
    }

    private static function calculateComputerLoanBuyFee($player) {
        $marketValue = isset($player['marktwert']) ? (float) $player['marktwert'] : 0;
        if ($marketValue <= 0) {
            return 0;
        }

        $range = self::getComputerMarketValueRange($marketValue);
        $minFee = max($range['min'], LoanDataService::getMinBuyFee($player));
        $maxFee = min($range['max'], LoanDataService::getMaxBuyFee($player));

        if ($minFee > $maxFee) {
            return self::roundMoney($marketValue);
        }

        return self::randomMoneyInRange($minFee, $maxFee);
    }


    private static function getSquadDepthTargets() {
        // CM23 Task 1209: Zielwerte aus der Formation des gerade bearbeiteten Vereins
        if (is_array(self::$_teamDepthTargets)) {
            return self::$_teamDepthTargets;
        }
        return array(
            'Torwart' => 2,
            'Abwehr' => 7,
            'Mittelfeld' => 7,
            'Sturm' => 4
        );
    }

    private static function positionFitsTransferNeeds($player, $needs, $squad, $traitNeedScore = 0) {
        $traitNeedScore = max(0, (int) $traitNeedScore);
        if (!count($needs)) {
            // Clubs with a complete squad must still participate in the market:
            // they can replace weaker players or react to an attractive opportunity.
            if ($traitNeedScore > 0) {
                return (rand(1, 100) <= min(90, 55 + ($traitNeedScore * 4)));
            }
            return (rand(1, 100) <= 35);
        }

        if (isset($player['position']) && in_array($player['position'], $needs)) {
            return true;
        }

        // A very good specialist can still be interesting if the squad is not full,
        // but hard positional shortages remain the main driver.
        return ($traitNeedScore >= 6 && rand(1, 100) <= 35);
    }

    private static function getPositionNeeds($positionsCount) {
        $minimum = self::getSquadDepthTargets();

        $needs = array();
        foreach ($minimum as $position => $minCount) {
            $count = isset($positionsCount[$position]) ? $positionsCount[$position] : 0;
            if ($count < $minCount) {
                $needs[] = $position;
            }
        }

        return $needs;
    }

    private static function getLendablePlayersForComputerTeam(WebSoccer $websoccer, DbConnection $db, $teamId, $needs) {
        $wherePosition = '';
        if (count($needs) > 0) {
            $positionParts = array();
            foreach ($needs as $position) {
                $positionParts[] = "'" . str_replace("'", "''", $position) . "'";
            }
            $wherePosition = " AND P.position IN (" . implode(',', $positionParts) . ")";
        }

        $query = "
            SELECT P.*, C.name AS lender_team_name, C.user_id AS lender_user_id
            FROM ". $websoccer->getConfig('db_prefix') ."_spieler AS P
            INNER JOIN ". $websoccer->getConfig('db_prefix') ."_verein AS C ON C.id = P.verein_id
            WHERE P.status = '1'
              AND P.verein_id <> '". (int) $teamId ."'
              AND P.transfermarkt <> '1'
              AND P.lending_fee > 0
              AND (P.lending_owner_id IS NULL OR P.lending_owner_id = 0)
              AND P.vertrag_spiele > '". (int) $websoccer->getConfig('lending_matches_min') ."'
              ". $wherePosition ."
            ORDER BY RAND()
            LIMIT 30";
        $result = $db->executeQuery($query);

        $players = array();
        while ($player = $result->fetch_assoc()) {
            $players[] = $player;
        }
        $result->free();

        return $players;
    }

    private static function getTeamBudgetRaw(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $sqlStr = "SELECT finanz_budget
                    FROM ". $websoccer->getConfig('db_prefix') ."_verein
                    WHERE id='". (int) $teamId ."'";
        $result = $db->executeQuery($sqlStr);
        $budget = $result->fetch_array();
        $result->free();

        return (int) $budget['finanz_budget'];
    }

    private static function createComputerLoanRequest(
        WebSoccer $websoccer,
        DbConnection $db,
        $borrowerTeamId,
        $player,
        $matches,
        $salaryShare = 100,
        $optionType = 'none',
        $buyFee = 0
    ) {
        $borrowerTeam = TeamsDataService::getTeamSummaryById($websoccer, $db, $borrowerTeamId);
        $borrowerUserId = isset($borrowerTeam['user_id']) ? (int) $borrowerTeam['user_id'] : 0;

        LoanRequestDataService::createRequest(
            $websoccer,
            $db,
            $player,
            $borrowerTeamId,
            $borrowerUserId,
            $matches,
            (int) $player['lending_fee'],
            $salaryShare,
            $optionType,
            $buyFee,
            true
        );

        echo "--- LOAN REQUEST: ". $player['id'] ." -> ". $borrowerTeamId ."\n";
    }

    private static function executeComputerLoan(
        WebSoccer $websoccer,
        DbConnection $db,
        $borrowerTeamId,
        $player,
        $matches,
        $totalFee,
        $salaryShare = 100,
        $optionType = 'none',
        $buyFee = 0
    ) {
        $borrowerTeam = TeamsDataService::getTeamSummaryById($websoccer, $db, $borrowerTeamId);
        $lenderTeamId = (int) $player['verein_id'];

        BankAccountDataService::debitAmount(
            $websoccer,
            $db,
            $borrowerTeamId,
            $totalFee,
            'lending_fee_subject',
            $player['lender_team_name']
        );

        BankAccountDataService::creditAmount(
            $websoccer,
            $db,
            $lenderTeamId,
            $totalFee,
            'lending_fee_subject',
            $borrowerTeam['team_name']
        );

        $updStr = "UPDATE ". $websoccer->getConfig('db_prefix') . "_spieler
                    SET lending_matches = '". (int) $matches ."',
                        lending_owner_id = '". $lenderTeamId ."',
                        verein_id = '". (int) $borrowerTeamId ."'
                    WHERE id = '". (int) $player['id'] ."'";
        $db->executeQuery($updStr);

        LoanDataService::createLoan(
            $websoccer,
            $db,
            $player['id'],
            $lenderTeamId,
            $borrowerTeamId,
            $matches,
            $player['lending_fee'],
            $salaryShare,
            $optionType,
            $buyFee
        );

        LoanDataService::closeOffer($websoccer, $db, $player['id'], 'accepted');

        if (class_exists('LoanRequestDataService')) {
            LoanRequestDataService::expireOpenRequestsForPlayer($websoccer, $db, $player['id']);
        }

        echo "--- BORROWED: ". $player['id'] ." -> ". $borrowerTeamId ."\n";

        $loanDetails = array(
            'matches' => (int) $matches,
            'loan_fee_per_match' => (int) $player['lending_fee'],
            'total_fee' => (int) $totalFee,
            'salary_share_percent' => (int) $salaryShare,
            'buy_fee' => (int) $buyFee,
            'option_type' => $optionType
        );

        if ((int) $player['lender_user_id'] > 0) {
            TransferMessagesDataService::createLoanMessage(
                $websoccer,
                $db,
                $player['lender_user_id'],
                'started',
                $player['id'],
                $lenderTeamId,
                $borrowerTeamId,
                $loanDetails,
                $borrowerTeamId
            );
        }

        if (!empty($borrowerTeam['user_id'])) {
            TransferMessagesDataService::createLoanMessage(
                $websoccer,
                $db,
                $borrowerTeam['user_id'],
                'started',
                $player['id'],
                $lenderTeamId,
                $borrowerTeamId,
                $loanDetails,
                $lenderTeamId
            );
        }
    }

    private static function getLoanProfile(WebSoccer $websoccer, DbConnection $db, $teamId, $squad) {
        $result = $db->executeQuery(
            "SELECT tactical_style, finanz_budget, strength
             FROM ". $websoccer->getConfig('db_prefix') ."_verein
             WHERE id = '". (int) $teamId ."'"
        );

        $team = $result->fetch_assoc();
        $result->free();

        return array(
            'tactical_style' => isset($team['tactical_style']) ? $team['tactical_style'] : '',
            'budget' => isset($team['finanz_budget']) ? (int) $team['finanz_budget'] : 0,
            'strength' => isset($team['strength']) ? (int) $team['strength'] : 0,
            'avg_strength' => self::calculateAverageStrength($squad)
        );
    }

    private static function scoreLoanOfferCandidate($player, $profile) {
        $score = 0;
        $playerStrength = self::calculatePlayerStrengthX($player);

        if ($playerStrength < $profile['avg_strength'] * 0.90) {
            $score += 20;
        }

        if ((int) $player['age'] <= 22) {
            $score += 25;
        } elseif ((int) $player['age'] <= 25) {
            $score += 10;
        }

        if ((int) $player['w_talent'] >= 4) {
            $score += 15;
        }

        if ($profile['tactical_style'] == 'youth_focused' || $profile['tactical_style'] == 'youth-focused') {
            $score += 10;
        }

        if ((int) $player['vertrag_gehalt'] > 0 && $profile['budget'] < ((int) $player['vertrag_gehalt'] * 20)) {
            $score += 10;
        }

        return $score;
    }

    private static function calculateComputerLoanSalaryShare($player, $profile) {
        if ((int) $player['vertrag_gehalt'] > 0 && $profile['budget'] < ((int) $player['vertrag_gehalt'] * 15)) {
            return 70;
        }

        if ((int) $player['age'] <= 22 && (int) $player['w_talent'] >= 4) {
            return 80;
        }

        return 100;
    }

    private static function calculateComputerLoanOptionType($player, $profile) {
        if ((int) $player['age'] <= 22 && (int) $player['w_talent'] >= 4) {
            return LoanDataService::OPTION_NONE;
        }

        if ((int) $player['vertrag_gehalt'] > 0 && $profile['budget'] < ((int) $player['vertrag_gehalt'] * 12)) {
            return LoanDataService::OPTION_BUY;
        }

        return LoanDataService::OPTION_NONE;
    }

    private static function computerLoanStrengthFits($teamStrength, $candidate) {
        if ($teamStrength <= 0) {
            return true;
        }

        $playerStrength = self::calculatePlayerStrengthX($candidate);

        return (
            $playerStrength >= $teamStrength * 0.75
            && $playerStrength <= $teamStrength * 1.15
        );
    }

    private static function getTraitNeedsForTeam(WebSoccer $websoccer, DbConnection $db, $teamId) {
        $teamId = (int) $teamId;

        if (
            $teamId < 1
            || !class_exists('SquadPlannerDataService')
            || !class_exists('PlayerTraitsDataService')
        ) {
            return array();
        }

        try {
            return SquadPlannerDataService::getTraitNeedsForTeam(
                $websoccer,
                $db,
                $teamId
            );
        } catch (Exception $e) {
            return array();
        }
    }

    private static function scorePlayerForTraitNeeds(
        WebSoccer $websoccer,
        DbConnection $db,
        $player,
        $traitNeeds
    ) {
        if (
            !class_exists('PlayerTraitsDataService')
            || !is_array($traitNeeds)
            || !count($traitNeeds)
        ) {
            return 0;
        }

        if (!isset($player['id']) || (int) $player['id'] < 1) {
            return 0;
        }

        $position = isset($player['position']) ? $player['position'] : '';
        $filteredNeeds = array();

        foreach ($traitNeeds as $need) {
            if (
                isset($need['position'])
                && strlen($position)
                && $need['position'] != $position
            ) {
                continue;
            }

            $filteredNeeds[] = $need;
        }

        if (!count($filteredNeeds)) {
            return 0;
        }

        $traitMap = PlayerTraitsDataService::getTraitMapFromPlayerArray(
            $websoccer,
            $db,
            $player
        );

        return PlayerTraitsDataService::getTraitNeedScore(
            $traitMap,
            $filteredNeeds
        );
    }

    public static function sortByCpuTraitNeedScore($a, $b) {
        $scoreA = isset($a['cpu_trait_need_score']) ? (int) $a['cpu_trait_need_score'] : 0;
        $scoreB = isset($b['cpu_trait_need_score']) ? (int) $b['cpu_trait_need_score'] : 0;

        if ($scoreA == $scoreB) {
            return 0;
        }

        return ($scoreA > $scoreB) ? -1 : 1;
    }

    private static function countOffersForPlayerId(WebSoccer $websoccer, DbConnection $db, $playerId) {
        $query = "SELECT COUNT(*) AS offers
                  FROM ". $websoccer->getConfig('db_prefix') ."_transfer_angebot
                  WHERE spieler_id = '". (int) $playerId ."'
                    AND (user_id IS NULL OR user_id <= 0)";
        $result = $db->executeQuery($query);
        $offer = $result->fetch_assoc();
        $result->free();

        return (int) $offer['offers'];
    }

    public static function deleteTooManyOffers(
        WebSoccer $websoccer,
        DbConnection $db,
        $maxOffersPerPlayer = 3
    ) {
        $maxOffersPerPlayer = max(1, (int) $maxOffersPerPlayer);
        $table = $websoccer->getConfig('db_prefix') . "_transfer_angebot";

        $query = "SELECT spieler_id
                  FROM ". $table ."
                  WHERE user_id IS NULL OR user_id <= 0
                  GROUP BY spieler_id
                  HAVING COUNT(*) > ". $maxOffersPerPlayer;
        $result = $db->executeQuery($query);

        $playerIds = array();
        while ($row = $result->fetch_assoc()) {
            $playerIds[] = (int) $row['spieler_id'];
        }
        $result->free();

        foreach ($playerIds as $playerId) {
            self::trimCpuOffers(
                $websoccer,
                $db,
                "spieler_id = ". $playerId,
                $maxOffersPerPlayer
            );
        }
    }

    private static function deleteTooManyTeamOffers(
        WebSoccer $websoccer,
        DbConnection $db,
        $maxOffersPerTeam = 3
    ) {
        $maxOffersPerTeam = max(1, (int) $maxOffersPerTeam);
        $table = $websoccer->getConfig('db_prefix') . "_transfer_angebot";

        $query = "SELECT verein_id
                  FROM ". $table ."
                  WHERE user_id IS NULL OR user_id <= 0
                  GROUP BY verein_id
                  HAVING COUNT(*) > ". $maxOffersPerTeam;
        $result = $db->executeQuery($query);

        $teamIds = array();
        while ($row = $result->fetch_assoc()) {
            $teamIds[] = (int) $row['verein_id'];
        }
        $result->free();

        foreach ($teamIds as $teamId) {
            self::trimCpuOffers(
                $websoccer,
                $db,
                "verein_id = ". $teamId,
                $maxOffersPerTeam
            );
        }
    }

    private static function trimCpuOffers(
        WebSoccer $websoccer,
        DbConnection $db,
        $where,
        $limit
    ) {
        $table = $websoccer->getConfig('db_prefix') . "_transfer_angebot";

        $query = "SELECT id, spieler_id
                  FROM ". $table ."
                  WHERE (user_id IS NULL OR user_id <= 0)
                    AND ". $where ."
                  ORDER BY (COALESCE(abloese,0) + handgeld) DESC, datum DESC, id DESC";
        $result = $db->executeQuery($query);

        $position = 0;
        $deleteIds = array();
        $affectedPlayers = array();

        while ($row = $result->fetch_assoc()) {
            $position++;

            if ($position > (int) $limit) {
                $deleteIds[] = (int) $row['id'];
                $affectedPlayers[(int) $row['spieler_id']] = true;
            }
        }
        $result->free();

        if (count($deleteIds)) {
            $db->executeQuery(
                "DELETE FROM ". $table ."
                 WHERE id IN (". implode(',', $deleteIds) .")"
            );
            // keep ishighest correct (the users' budget check relies on it)
            foreach (array_keys($affectedPlayers) as $playerId) {
                TransfermarketDataService::updateHighestOffer($websoccer, $db, $playerId);
            }
        }
    }

    private static function cleanupComputerTransferOffers(WebSoccer $websoccer, DbConnection $db) {
        $prefix = $websoccer->getConfig('db_prefix');
        $table = $prefix . "_transfer_angebot";

        // Remove invalid CPU offers (missing objects, own players, or players no longer listed).
        $query = "SELECT A.id
                  FROM ". $table ." AS A
                  LEFT JOIN ". $prefix ."_spieler AS P ON P.id = A.spieler_id
                  LEFT JOIN ". $prefix ."_verein AS V ON V.id = A.verein_id
                  WHERE (A.user_id IS NULL OR A.user_id <= 0)
                    AND (
                        P.id IS NULL
                        OR V.id IS NULL
                        OR P.transfermarkt <> '1'
                        OR P.verein_id = A.verein_id
                    )";
        $result = $db->executeQuery($query);

        $deleteIds = array();
        while ($row = $result->fetch_assoc()) {
            $deleteIds[] = (int) $row['id'];
        }
        $result->free();

        // Keep only the strongest/latest CPU offer for the same club and player.
        $duplicateQuery = "SELECT spieler_id, verein_id
                           FROM ". $table ."
                           WHERE user_id IS NULL OR user_id <= 0
                           GROUP BY spieler_id, verein_id
                           HAVING COUNT(*) > 1";
        $duplicates = $db->executeQuery($duplicateQuery);

        while ($pair = $duplicates->fetch_assoc()) {
            $pairQuery = "SELECT id
                          FROM ". $table ."
                          WHERE spieler_id='". (int) $pair['spieler_id'] ."'
                            AND verein_id='". (int) $pair['verein_id'] ."'
                            AND (user_id IS NULL OR user_id <= 0)
                          ORDER BY (COALESCE(abloese,0) + handgeld) DESC, datum DESC, id DESC";
            $pairResult = $db->executeQuery($pairQuery);

            $keepFirst = true;
            while ($offer = $pairResult->fetch_assoc()) {
                if ($keepFirst) {
                    $keepFirst = false;
                } else {
                    $deleteIds[] = (int) $offer['id'];
                }
            }

            $pairResult->free();
        }
        $duplicates->free();

        $deleteIds = array_values(array_unique($deleteIds));

        if (count($deleteIds)) {
            $db->executeQuery(
                "DELETE FROM ". $table ."
                 WHERE id IN (". implode(',', $deleteIds) .")"
            );
        }
    }

	public static function deleteOfferByPlayerId(WebSoccer $websoccer, DbConnection $db, $playerId) {

		$delStr = "DELETE FROM ". $websoccer->getConfig('db_prefix') ."_transfer_angebot
                   WHERE spieler_id='".$playerId."'";
		$db->executeQuery($delStr);

	}

	/*
	 * find player with offer but not on TL and delete the offers
	 */
	public static function offerButNotONTL(WebSoccer $websoccer, DbConnection $db) {

	    $sqlStr = "SELECT S.transfermarkt, T.*
                FROM ". $websoccer->getConfig('db_prefix') ."_transfer_angebot AS T,
                     ". $websoccer->getConfig('db_prefix') ."_spieler AS S
                WHERE S.id=T.spieler_id
                  AND S.transfermarkt='0'";
        $result = $db->executeQuery($sqlStr);

        while ($player = $result->fetch_assoc()) {

            echo"447: deleting offer if not on TL: ". $player['spieler_id'] ."\n";
            if (class_exists('TransferAuditDataService')) {
                TransferAuditDataService::logOffersBeforeDelete($websoccer, $db, $player['spieler_id'], 'not_on_tl');
            }
            ComputerTransfersDataService::deleteOfferByPlayerId(
                $websoccer,
                $db,
                $player['spieler_id']
            );
        }
	}

	/*
	 * find player with offer but not on TL and delete the offers
	 */
	public static function TLExpired(WebSoccer $websoccer, DbConnection $db) {

	    $now = $websoccer->getNowAsTimestamp();

	    // CM23 2026-09-28: only listings WITHOUT bids. Auctions with bids are resolved by
	    // TransfermarketDataService::executeOpenTransfers(); deleting them here killed
	    // user and CPU bids without a transfer.
	    $sqlStr = "SELECT S.id
                FROM ". $websoccer->getConfig('db_prefix') ."_spieler AS S
                WHERE S.transfermarkt='1'
                  AND S.transfer_ende<$now
                  AND NOT EXISTS (
                      SELECT 1 FROM ". $websoccer->getConfig('db_prefix') ."_transfer_angebot AS A
                      WHERE A.spieler_id = S.id
                  )";
	    $result = $db->executeQuery($sqlStr);

	    while ($player = $result->fetch_assoc()) {

	        $updStr = "UPDATE ". $websoccer->getConfig('db_prefix') ."_spieler
                        SET transfermarkt='0',
                            transfer_start='0',
                            transfer_ende='0'
                        WHERE id='".$player['id']."'";

	        echo"468:". $updStr ."\n";
	        $db->executeQuery($updStr);
	    }
	}

}
