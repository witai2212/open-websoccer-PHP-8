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
 * Simulates whole matches or only parts of it (e.g minutes 10 to 15).
 * The actual simulation logic is implemented by a simulation strategy (see ISimulationStrategy).
 * The simulator only triggers the actions within a match. 
 * 
 * @author Ingo Hofmann
 */
class Simulator {

	private $_db;
	private $_websoccer;
	private $_simStrategy;
	private $_observers;
	
	/**
	 * @return ISimulationStrategy used simulation strategy implementation.
	 */
	public function getSimulationStrategy() {
		return $this->_simStrategy;
	}
    
	/**
	 * Initilialize new simulator.
	 * 
	 * @param DbConnection $db database connection.
	 * @param WebSoccer $websoccer Application context.
	 * @throws Exception if simulation strategy class could not be found.
	 */
    public function __construct(DbConnection $db, WebSoccer $websoccer) {
    	
    	$strategyClass = $websoccer->getConfig('sim_strategy');
    	if (!class_exists($strategyClass)) {
    		throw new Exception('simulation strategy class not found: ' . $strategyClass);
    	}
    	$this->_websoccer = $websoccer;
    	$this->_db = $db;
    	$this->_simStrategy = new $strategyClass($websoccer);
    	$this->_simStrategy->attachObserver(new DefaultSimulationObserver());
    	$this->_observers = array();
    }
    
    /**
     * Attaches new event observer.
     * 
     * @param ISimulatorObserver $observer event observer.
     */
    public function attachObserver(ISimulatorObserver $observer) {
    	$this->_observers[] = $observer;
    }
    
    /**
     * Simulates the specified match by the number of specified minutes.
     * 
     * @param SimulationMatch $match match to simulate.
     * @param int $minutes number of minutes to simuate.
     */
    public function simulateMatch(SimulationMatch $match, $minutes) {
    	if ($match->minute == null) {
    		$match->minute = 0;
    	}
    	
    	// start the match
    	if ($match->minute == 0) {
	    	foreach ($this->_observers as $observer) {
	    		$observer->onBeforeMatchStarts($match);
	    	}
    	}
    	
    	// match might be completed already before simulation, e.g. when there is no formation provided
    	if ($match->isCompleted) {
    		$this->completeMatch($match);
    		return;
    	}
    	
    	// complete match if team has no players
    	if (!$this->_hasPlayers($match->homeTeam) || !$this->_hasPlayers($match->guestTeam)) {
    		$this->completeMatch($match);
    		return;
    	}
    	
    	// Determine regular match end minute only once.
    	// It must remain stable across multiple simulation runs.
    	if ($match->regularEndMinute < 91 || $match->regularEndMinute > 95) {
    	    $match->regularEndMinute = 90 + SimulationHelper::getMagicNumber(1, 5);
    	}
    	
    	$regularEndMinute = $match->regularEndMinute;
    	
    	for ($simMinute = 1; $simMinute <= $minutes; $simMinute++) {
    		$match->minute = $match->minute + 1;
    		
    		if ($match->minute == 1) {
    			$this->_simStrategy->kickoff($match);
    		} else {
    			SimulationHelper::checkAndExecuteSubstitutions($match, $match->homeTeam, $this->_observers);
    			SimulationHelper::checkAndExecuteSubstitutions($match, $match->guestTeam, $this->_observers);
    		}
    		
    		// execute next action
    		$actionName = $this->_simStrategy->nextAction($match);
    		$this->_simStrategy->$actionName($match);
    		
    		// increase minutes played
    		$this->_increaseMinutesPlayed($match->homeTeam);
    		$this->_increaseMinutesPlayed($match->guestTeam);
    		
    		// match ended?
    		// two possibilities: 
    		// a. Normal matches end after regular time
    		// b. if penalty shooting is enabled, play extension if there is no result after 90 minutes
    		// old: $lastMinute = 90 + SimulationHelper::getMagicNumber(1, 5);
    		if ($match->penaltyShootingEnabled || $match->type == 'Pokalspiel') {
    			
    			// match ended after regular or extension time with a winner
    			if (($match->minute == 91 || $match->minute == 121)
    				&& ($match->type != 'Pokalspiel' && $match->homeTeam->getGoals() != $match->guestTeam->getGoals()
    						|| $match->type == 'Pokalspiel' && !SimulationCupMatchHelper::checkIfExtensionIsRequired($this->_websoccer, $this->_db, $match))) {
    				
    				$this->completeMatch($match);
    				break;
    				
    				// no winner after extension time -> penalty shooting
    			} elseif ($match->minute == 121 
    					&& ($match->type != 'Pokalspiel' && $match->homeTeam->getGoals() == $match->guestTeam->getGoals()
    							|| $match->type == 'Pokalspiel' && SimulationCupMatchHelper::checkIfExtensionIsRequired($this->_websoccer, $this->_db, $match))) {
    				
    				$this->_simStrategy->penaltyShooting($match);
    				
    				// we have a winner now
    				if ($match->type == 'Pokalspiel') {
    					
    					// home team won
    					if ($match->homeTeam->getGoals() > $match->guestTeam->getGoals()) {
    						SimulationCupMatchHelper::createNextRoundMatchAndPayAwards($this->_websoccer, $this->_db, 
    							$match->homeTeam->id, $match->guestTeam->id, $match->cupName, $match->cupRoundName, $match->id); // CM23 Task 1103: match id for idempotent cup progression
    						
    					// guest team won
    					} else {
    						SimulationCupMatchHelper::createNextRoundMatchAndPayAwards($this->_websoccer, $this->_db,
    							$match->guestTeam->id, $match->homeTeam->id, $match->cupName, $match->cupRoundName, $match->id); // CM23 Task 1103: match id for idempotent cup progression
    					}
    				}
    				
    				$this->completeMatch($match);
    				break;
    				
    			}
    			
    			// regular match
    		} elseif ($match->minute >= $regularEndMinute) {
    			$this->completeMatch($match);
    			break;
    		}
    		
    	}
    	
    }
    
    /**
     * CM23 Task 1205: scope of the completion lock ('match' = cm23_spiel). Null = no lock (e.g. youth matches,
     * whose ids overlap with cm23_spiel ids).
     */
    private $_completionScope = null;

    public function setCompletionScope($scope) {
    	$this->_completionScope = $scope;
    }

    /**
     * Returns TRUE if this request may run the completion of the match (first time), FALSE if it ran before.
     * If the lock table cannot be used, the completion runs as before (never blocks the simulation).
     */
    private function claimMatchCompletion($match) {
    	if ($this->_completionScope === null || (int) $match->id <= 0) {
    		return TRUE;
    	}
    	$table = $this->_websoccer->getConfig('db_prefix') . '_match_completion';
    	try {
    		if (!self::$_completionTableChecked) {
    			$this->_db->executeQuery("CREATE TABLE IF NOT EXISTS " . $table . " (
    				match_id INT(10) NOT NULL,
    				scope VARCHAR(16) NOT NULL,
    				completed_at INT(11) NOT NULL,
    				PRIMARY KEY (match_id, scope)
    			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    			self::$_completionTableChecked = TRUE;
    		}
    		$this->_db->executeQuery("INSERT IGNORE INTO " . $table . " (match_id, scope, completed_at) VALUES ("
    			. (int) $match->id . ", '" . $this->_db->connection->real_escape_string($this->_completionScope) . "', "
    			. (int) $this->_websoccer->getNowAsTimestamp() . ")");
    		return ((int) $this->_db->connection->affected_rows === 1);
    	} catch (Exception $e) {
    		return TRUE;
    	}
    }

    private static $_completionTableChecked = FALSE;

    /**
     * called when match is considered as completed.
     * 
     * @param SimulationMatch $match
     */
    private function completeMatch($match) {
    	$match->isCompleted = TRUE;

    	// CM23 Task 1205: Abschluss-Buchungen (Gehalt, Sponsor, Zuschauer, Plugins) nur einmal pro Spiel.
    	// Bricht ein Lauf nach den Buchungen, aber vor berechnet = 1 ab, simuliert der naechste Lauf
    	// das Spielende erneut. Ohne diese Sperre wurde dann doppelt oder dreifach gebucht.
    	if (!$this->claimMatchCompletion($match)) {
    		echo "m_id: " . $match->id . " completion already processed - bookings skipped\n";
    		return;
    	}
    	 
    	foreach ($this->_observers as $observer) {
    		$observer->onMatchCompleted($match);
    	}
    	
    	// trigger plug-ins
    	$event = new MatchCompletedEvent($this->_websoccer, $this->_db, I18n::getInstance($this->_websoccer->getConfig('supported_languages')), 
    			$match);
    	PluginMediator::dispatchEvent($event);
    }
    
    // updates player statistics after each played minute (players loose freshness over time etc.)
    private function _increaseMinutesPlayed(SimulationTeam $team) {
    	foreach ($team->positionsAndPlayers as $position => $players) {
    		foreach ($players as $player) {
    			$player->setMinutesPlayed($player->getMinutesPlayed() + 1, 
    					$this->_websoccer->getConfig('sim_decrease_freshness'));
    		}
    	}
    }
    
    // determines whether team has enough players on pitch.
    private function _hasPlayers(SimulationTeam $team) {
    	if (!is_array($team->positionsAndPlayers) || count($team->positionsAndPlayers) == 0) {
    		return FALSE;
    	}
    	
    	$noOfPlayers = 0;
    	foreach ($team->positionsAndPlayers as $position => $players) {
    		foreach ($players as $player) {
    			$noOfPlayers++;
    		}
    	}
    	return ($noOfPlayers > 5);
    }
    
}
?>