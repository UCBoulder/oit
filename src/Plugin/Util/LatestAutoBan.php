<?php

namespace Drupal\oit\Plugin\Util;

use Drupal\Core\Database\Connection;
use Drupal\oit\Plugin\TeamsAlert;
use Drupal\Core\State\State;

/**
 * Sends a Teams message with the count of newly banned IPs.
 */
class LatestAutoBan {

  /**
   * Run Database query.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $connection;

  /**
   * Send teams alert.
   *
   * @var \Drupal\oit\Plugin\TeamsAlert
   */
  protected $teamsAlert;

  /**
   * State.
   *
   * @var \Drupal\Core\State\State
   */
  protected $state;

  /**
   * Get the latest banned id.
   *
   * @var int
   */
  public $latestBanId;

  /**
   * Get the last banned id.
   *
   * @var int
   */
  public $lastBanId;

  /**
   * Constructs a new LatestAutoBan object.
   *
   * @param \Drupal\Core\Database\Connection $connection
   *   The database connection.
   * @param \Drupal\oit\Plugin\TeamsAlert $teams_alert
   *   The Teams alert service.
   * @param \Drupal\Core\State\State $state
   *   The state service.
   */
  public function __construct(
    Connection $connection,
    TeamsAlert $teams_alert,
    State $state,
  ) {
    $this->connection = $connection;
    $this->teamsAlert = $teams_alert;
    $this->state = $state;

    $query = $this->connection->select('advban_ip', 'bi');
    $query->addExpression('MAX(bi.iid)');
    $this->latestBanId = (int) $query->execute()->fetchField();

    $this->lastBanId = (int) $this->state->get('ban_ip_last_id');
  }

  /**
   * Send a Teams message with the count of IPs banned since the last check.
   */
  public function messageLatestIps(): void {
    $query = $this->connection->select('advban_ip', 'bi');
    $query->condition('bi.iid', $this->lastBanId, '>');
    $query->condition('bi.iid', $this->latestBanId, '<=');
    $count = (int) $query->countQuery()->execute()->fetchField();

    if ($count > 0) {
      $message = $count === 1
        ? '**Autoban:** 1 new IP banned since last check.'
        : "**Autoban:** $count new IPs banned since last check.";
      $this->teamsAlert->sendMessage($message, ['live']);
    }
    $this->setLastBanId();
  }

  /**
   * Persist the latest ban ID to state after sending the Teams message.
   */
  public function setLastBanId(): void {
    $this->state->set('ban_ip_last_id', $this->latestBanId);
  }

}
