<?php
	use shanemcc\phpdb\DB;
	require_once(dirname(__FILE__) . '/../classes/BindTaskWorker.php');

	/**
	 * Task to add a domain to bind.
	 *
	 * Payload should be a json string with 'domain' field.
	 */
	class bind_add_domain extends BindTaskWorker {
		public function run($job) {
			$payload = $job->getPayload();

			if (isset($payload['domain'])) {
				$domain = Domain::loadFromDomain(DB::get(), $payload['domain']);

				if ($domain !== FALSE) {
					$isDependant = !empty($payload['__dependant']);
					$result = $this->writeZoneFile($domain, $isDependant, $payload['__actor'] ?? null, $payload['__depth'] ?? 1);
					if ($result === false) {
						$job->setResult('SKIPPED');
					} else {
						$job->setResult('OK');
					}
				} else {
					$job->setError('Unknown domain: ' . $payload['domain']);
				}
			} else {
				$job->setError('Missing fields in payload.');
			}
		}
	}
