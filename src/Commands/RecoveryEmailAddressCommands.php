<?php

namespace Drupal\recovery_email_address\Commands;

use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for recovery_email_address module.
 */
class RecoveryEmailAddressCommands extends DrushCommands {

  /**
   * Sync usernames to match user email addresses.
   *
   * Ensures uniqueness and 60-character username limit. If a collision
   * occurs (another account already uses that username), a hyphen and the
   * user's UID are appended, truncated as needed.
   *
   * @command recovery:sync-usernames
   * @aliases rsyu
   * @option dry-run Show changes without saving. Defaults to TRUE.
   * @option limit Limit the number of users processed. Defaults to 0 (no limit).
   * @option starting-uid Start processing from this UID (exclusive). Defaults to 0.
   * @option show-skipped Output details about skipped accounts. Defaults to FALSE.
   *
   * @usage drush recovery:sync-usernames --dry-run=1
   *   Preview the changes without saving.
   * @usage drush recovery:sync-usernames --dry-run=0
   *   Apply changes and save updated usernames.
   */
  public function syncUsernames(array $options = [
    'dry-run' => TRUE,
    'limit' => 0,
    'starting-uid' => 0,
    'show-skipped' => FALSE,
  ]) : int {
    $dry_run = (bool) $options['dry-run'];
    $limit = (int) $options['limit'];
    $starting_uid = (int) $options['starting-uid'];
    $show_skipped = (bool) $options['show-skipped'];

    $storage = \Drupal::entityTypeManager()->getStorage('user');
    $query = \Drupal::entityQuery('user');
    $query->condition('uid', $starting_uid, '>');
    $query->condition('status', 0, '>=');
    $query->accessCheck(FALSE);
    $query->sort('uid', 'ASC');
    if ($limit > 0) {
      $query->range(0, $limit);
    }
    $uids = $query->execute();

    if (empty($uids)) {
      $this->logger()->notice('No users found to process.');
      return self::EXIT_SUCCESS;
    }

    $total = count($uids);
    $this->logger()->notice('Starting recovery_email_address username sync for @count accounts. Dry run: @dry.', [
      '@count' => $total,
      '@dry' => $dry_run ? 'yes' : 'no',
    ]);
    $this->io()->text(sprintf('Processing %d user accounts%s.', $total, $dry_run ? ' (dry run)' : ''));
    $this->io()->progressStart($total);

    $count_changed = 0;
    $count_skipped = 0;
    $skipped_details = [];
    $authmap = \Drupal::hasService('externalauth.authmap') ? \Drupal::service('externalauth.authmap') : NULL;

    foreach (User::loadMultiple($uids) as $user) {
      $uid = (int) $user->id();
      $current_username = $user->getAccountName() ?? '';
      $mail = $user->getEmail() ?? '';
      $mail_display = $mail !== '' ? $mail : '(no email)';
      $this->logger()->info('Processing uid @uid (username: "@name", email: "@mail").', [
        '@uid' => $uid,
        '@name' => $current_username,
        '@mail' => $mail_display,
      ]);
      $this->io()->text(sprintf('Processing uid %d (username: %s, email: %s)', $uid, $current_username ?: '(empty)', $mail_display));

      $skip_reason = NULL;
      $desired = NULL;

      if ($uid === 0) {
        $skip_reason = 'Skip anonymous account (uid 0).';
      }
      elseif ($user->hasRole('administrator')) {
        $skip_reason = 'Skip account with administrator role.';
      }
      elseif ($this->isLdapLinked($user, $authmap)) {
        $skip_reason = 'Skip LDAP-linked account.';
      }
      elseif ($mail === '') {
        $skip_reason = 'Skip account without email.';
      }
      else {
        $desired = $this->buildUniqueUsername($mail, $uid, $storage);
        if ($current_username === $desired) {
          $skip_reason = 'Username already matches email.';
        }
      }

      if ($skip_reason) {
        $skipped_details[$uid] = $skip_reason;
        $count_skipped++;
        $this->logger()->notice('Skipping uid @uid: @reason', [
          '@uid' => $uid,
          '@reason' => $skip_reason,
        ]);
        if ($show_skipped) {
          $this->io()->text(sprintf('Skipping uid %d: %s', $uid, $skip_reason));
        }
        $this->io()->progressAdvance();
        continue;
      }

      if ($dry_run) {
        $this->io()->text(sprintf('Would update uid %d: "%s" -> "%s"', $uid, $current_username, $desired));
        $count_changed++;
        $this->io()->progressAdvance();
        continue;
      }

      try {
        $user->setUsername($desired);
        $user->save();
        $this->logger()->notice('Updated uid @uid: "@from" -> "@to"', [
          '@uid' => $uid,
          '@from' => $current_username,
          '@to' => $desired,
        ]);
        $count_changed++;

        if ($count_changed % 100 === 0) {
          $this->logger()->notice('Progress: @changed usernames updated so far.', [
            '@changed' => $count_changed,
          ]);
          $this->io()->text(sprintf('Progress: %d usernames updated.', $count_changed));
        }
      }
      catch (\Throwable $exception) {
        $error_message = sprintf('Failed to update uid %d: %s', $uid, $exception->getMessage());
        $this->logger()->error($error_message);
        $skipped_details[$uid] = 'Failed to update: ' . $exception->getMessage();
        $count_skipped++;
        if ($show_skipped) {
          $this->io()->text($error_message);
        }
      }

      $this->io()->progressAdvance();
    }

    $this->io()->progressFinish();
    $this->logger()->notice('Completed username sync. Changed: @changed, Skipped: @skipped.', [
      '@changed' => $count_changed,
      '@skipped' => $count_skipped,
    ]);

    $this->io()->success(sprintf('Done. Changed: %d, Skipped: %d', $count_changed, $count_skipped));
    if ($show_skipped && $skipped_details) {
      $this->io()->newLine();
      $this->io()->text('Skipped accounts:');
      foreach ($skipped_details as $skipped_uid => $reason) {
        $this->io()->text(sprintf('  uid %d: %s', $skipped_uid, $reason));
      }
    }
    if ($dry_run) {
      $this->io()->note('Dry run only. No changes were saved. Re-run with --dry-run=0 to apply.');
    }

    return self::EXIT_SUCCESS;
  }

  /**
   * Build a unique username from an email address.
   *
   * @param string $email
   *   The user's email address.
   * @param int $uid
   *   The user's uid (used as a suffix to resolve collisions).
   * @param \Drupal\Core\Entity\EntityStorageInterface $storage
   *   The user storage to check for collisions.
   *
   * @return string
   *   A valid, unique username (<= 60 chars).
   */
  protected function buildUniqueUsername(string $email, int $uid, $storage) : string {
    $max_len = 60; // Username length limit in Drupal core.
    $base = mb_substr($email, 0, $max_len);
    $candidate = $base;

    // Check if another account already uses this username.
    $existing = $storage->loadByProperties(['name' => $candidate]);
    $existing_user = $existing ? reset($existing) : NULL;
    if ($existing_user && (int) $existing_user->id() !== $uid) {
      $suffix = '-' . $uid;
      $candidate = mb_substr($base, 0, $max_len - mb_strlen($suffix)) . $suffix;
    }

    return $candidate;
  }

  /**
   * Determine if a user appears to be linked to LDAP.
   *
   * @param \Drupal\user\UserInterface $user
   *   The user entity under inspection.
   * @param object|null $authmap
   *   The external auth mapping service, if available.
   *
   * @return bool
   *   TRUE if LDAP linkage is detected, FALSE otherwise.
   */
  protected function isLdapLinked(UserInterface $user, $authmap = NULL) : bool {
    $uid = (int) $user->id();
    if ($authmap) {
      $mapping = $authmap->get($uid, 'ldap_user');
      if (!$mapping) {
        $mapping = $authmap->get($uid, 'ldap_provider') ?: $authmap->get($uid, 'ldap');
      }
      if (!empty($mapping)) {
        return TRUE;
      }
    }

    $ldap_fields = [
      'ldap_user_current_dn',
      'ldap_user_puid',
      'ldap_user_puid_sid',
      'ldap_user_puid_property',
      'ldap_user_prov_entries',
    ];

    foreach ($ldap_fields as $field_name) {
      if ($user->hasField($field_name) && !$user->get($field_name)->isEmpty()) {
        return TRUE;
      }
    }

    return FALSE;
  }

}
