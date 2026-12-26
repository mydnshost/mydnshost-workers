<?php
	use shanemcc\phpdb\DB;
	require_once(dirname(__FILE__) . '/../classes/BindTaskWorker.php');

	/**
	 * Task to action a change to a zone file.
	 *
	 * Payload should be a json string with fields: 'domain', 'change'
	 */
	class bind_zone_changed extends BindTaskWorker {
		public function run($job) {
			$payload = $job->getPayload();

			if (isset($payload['domain']) && isset($payload['change'])) {

				// Get filename unless it was specified for us.
				if (isset($payload['filename'])) {
					$filename = $payload['filename'];
				} else {
					$filename = $this->bindConfig['zonedir'] . '/' . strtolower($payload['domain']) . '.db';
				}

				$domain = $payload['domain'];

				$commands = [];

				// %1$s == Domain Name
				// %2$s == Zone Filename
				// %3$s == Allowed IPs

				// Remove a domain (or delete as part of readd)
				if ($payload['change'] == 'remove' || $payload['change'] == 'readd') {
 					$commands[] = '/usr/sbin/rndc sync -clean %1$s';
					$commands[] = '/usr/sbin/rndc delzone %1$s';
					$commands[] = 'rm -v %2$s.*j*';
				}

				// Add a domain (Standalone or as part of readd)
				if ($payload['change'] == 'add' || $payload['change'] == 'readd') {
					$domain = Domain::loadFromDomain(DB::get(), $payload['domain']);
					if ($domain === FALSE) { $domain = $payload['domain']; }

					$hasKeys = ($domain instanceof Domain && !empty($domain->getZoneKeys()));

					$commands[] = 'chmod -v a+rwx %2$s';
					if ($hasKeys) {
						$commands[] = '/usr/sbin/rndc addzone %1$s \'{type master; file "%2$s"; allow-transfer { %3$s }; dnssec-policy "mydnshost"; };\'';
					} else {
						$commands[] = '/usr/sbin/rndc addzone %1$s \'{type master; file "%2$s"; allow-transfer { %3$s }; };\'';
					}
				}

				// Reload a domain.
				if ($payload['change'] == 'change') {
					$domain = Domain::loadFromDomain(DB::get(), $payload['domain']);
					if ($domain === FALSE) { $domain = $payload['domain']; }

					$commands[] = '/usr/sbin/rndc sync -clean %1$s';
					$commands[] = 'chmod -v a+rwx %2$s';
					$commands[] = '/usr/sbin/rndc reload %1$s';
				}

				// Get the serial we expect bind to load before asking it to do
				// so. The file can be rewritten by another change at any time,
				// and that newer serial only gets loaded by a later job.
				$expectedSerial = false;
				if (in_array($payload['change'], ['add', 'readd', 'change']) && file_exists($filename)) {
					$expectedSerial = $this->getFileSerial($filename);
				}

				// Run the appropriate commands.
				foreach ($commands as $cmd) {
					$command = $this->buildCommand('/usr/bin/sudo -n ' . $cmd . ' 2>&1', $domain, $filename);

					echo '====================', "\n";
					echo '$ Running Command: ', $command, "\n";
					echo '====================', "\n";
					$output = [];
					$returnCode = 0;
					exec($command, $output, $returnCode);
					echo implode("\n", $output), "\n";
					echo '==================== [', $returnCode, ']', "\n";
				}

				// rndc reload only queues the load, and if it fails bind
				// carries on serving the old copy, so check what actually got
				// loaded.
				$loadError = false;
				if ($expectedSerial !== false) {
					$loadError = $this->checkZoneLoaded($domain, $filename, $expectedSerial);
				}

				// Update the catalog zone unless noCatalog is passed.
				// (This will be passed when we are being called because of the catalog zone being updated.)
				if (!isset($payload['noCatalog'])) {
					$newjob = new JobInfo('', 'bind_update_catalog', $job->getPayload(), 'Zone changed for ' . $payload['domain'], $this->getCurrentJobId());
					$this->getTaskServer()->runBackgroundJob($newjob);
				}

				if ($loadError !== false) {
					$job->setError($loadError);
				} else {
					$job->setResult('OK');
				}
			} else {
				$job->setError('Missing fields in payload.');
			}
		}

		/**
		 * Get the SOA serial from a zone file.
		 *
		 * @param $filename Zone file to read.
		 * @return Serial, or false if there isn't one.
		 */
		private function getFileSerial($filename) {
			if (!preg_match('#\sSOA\s+\S+\s+\S+\s+\(\s*([0-9]+)#', file_get_contents($filename), $m)) {
				return false;
			}

			return $m[1];
		}

		/**
		 * Wait for bind to load the given serial (or newer).
		 *
		 * @param $domain Domain (or domain name) to check.
		 * @param $filename Zone file that bind should have loaded.
		 * @param $expected Serial that bind should have loaded.
		 * @return false if loaded, else an error message.
		 */
		private function checkZoneLoaded($domain, $filename, $expected) {
			$command = $this->buildCommand('/usr/bin/sudo -n /usr/sbin/rndc zonestatus %1$s 2>&1', $domain, $filename);
			$loaded = 'none';
			for ($i = 0; $i < 20; $i++) {
				$output = [];
				exec($command, $output);
				if (preg_match('#^serial: ([0-9]+)$#m', implode("\n", $output), $m)) {
					$loaded = $m[1];
					if ($loaded >= $expected) { return false; }
				}
				sleep(1);
			}

			$domainName = ($domain instanceof Domain) ? $domain->getDomainRaw() : $domain;
			$error = 'Zone ' . $domainName . ' failed to load serial ' . $expected . ' (bind has: ' . $loaded . '), check the bind log.';
			echo $error, "\n";
			return $error;
		}
	}
