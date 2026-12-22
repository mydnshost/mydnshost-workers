<?php
	use shanemcc\phpdb\DB;

	/**
	 * Task to check that users who log in with SSO are still allowed to.
	 *
	 * This catches anyone who isn't currently using the site, but may still
	 * have API keys that they are using.
	 */
	class refresh_sso_identities extends TaskWorker {
		public function run($job) {
			$results = ['ok' => 0, 'stale' => 0, 'failed' => 0, 'skipped' => 0];
			$failures = [];

			// If a provider is down then don't wait for it to fail for
			// everyone. The rest are still due so will be tried again next
			// time, in a different order in case it is only some that fail.
			$identities = SSO::getDueIdentities(DB::get());
			shuffle($identities);

			foreach ($identities as $identity) {
				$provider = $identity->getProvider();
				if (($failures[$provider] ?? 0) >= 3) { $results['skipped']++; continue; }

				$result = SSO::refresh($identity, ['SSO', 'isRefreshDue']);
				$results[$result]++;
				$failures[$provider] = ($result == 'failed') ? ($failures[$provider] ?? 0) + 1 : 0;

				echo 'Refreshed SSO identity ', $identity->getID(), ' for user ', $identity->getUserID(), ': ', $result, "\n";
			}

			$job->setResult('OK: ' . json_encode($results));
		}
	}
