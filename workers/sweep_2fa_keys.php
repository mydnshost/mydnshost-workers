<?php
	use shanemcc\phpdb\DB;

	/**
	 * Task to remove 2FA keys that are of no further use to anyone:
	 *   - Internal keys (the short-term codes given out after a 2FA push)
	 *     that have expired.
	 *   - Passkeys that were never verified before their challenge expired.
	 */
	class sweep_2fa_keys extends TaskWorker {
		public function run($job) {
			$removed = 0;

			$keys = TwoFactorKey::getSearch(DB::get())->where('internal', 'true')->where('expires', time(), '<')->find();
			foreach ($keys ?: [] as $key) {
				// 0 is never, not a long time ago.
				if ($key->getExpires() <= 0) { continue; }

				if ($key->delete()) { $removed++; }
			}

			$keys = TwoFactorKey::getSearch(DB::get())->where('active', 'false')->find();
			foreach ($keys ?: [] as $key) {
				if (!$key->isExpiredWebAuthnRegistration()) { continue; }

				$keyID = $key->getID();
				$keyInfo = $key->toArray();
				unset($keyInfo['user_id']);
				unset($keyInfo['key']);
				unset($keyInfo['internal']);
				unset($keyInfo['internaldata']);

				// It may have been verified since we looked.
				if ($key->deleteIfPending()) {
					// Unlike internal keys, there was a 2fa.created event
					// for these, so there needs to be one to say it has gone.
					EventQueue::get()->publish('2fa.deleted', [$key->getUserID(), $keyID, json_encode($keyInfo)]);
					$removed++;
				}
			}

			echo 'Removed ', $removed, ' 2FA key(s).', "\n";
			$job->setResult('OK');
		}
	}
