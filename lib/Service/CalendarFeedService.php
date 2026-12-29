<?php

declare(strict_types=1);

namespace OCA\NcVertragswerk\Service;

use OCA\NcVertragswerk\Db\Contract;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;

/**
 * Builds a read-only iCalendar (RFC 5545) feed of a user's upcoming contract
 * deadlines, so they can subscribe to it in the Nextcloud Calendar app and see
 * the dates they would be reminded about as a passive overview (#68). The
 * reminders themselves appear as events too, unless the user switched them off.
 *
 * The feed is hand-rolled rather than pulling in sabre/vobject: a few all-day
 * VEVENTs per contract are simple, it keeps the service dependency-free (and
 * thus unit-testable without NC's 3rdparty autoloader), and gives full control
 * over escaping and line folding.
 */
class CalendarFeedService {

	private const PRODID = '-//cpcMomentum//VertragsWerk//DE';

	public function __construct(
		private ReminderService $reminderService,
		private SettingsService $settingsService,
		private ITimeFactory $timeFactory,
		private IL10N $l10n,
	) {
	}

	/**
	 * The full VCALENDAR document for a user, ready to serve as text/calendar.
	 */
	public function buildIcs(string $userId): string {
		$dtstamp = $this->timeFactory->getDateTime()->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');

		$lines = [
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:' . self::PRODID,
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'X-WR-CALNAME:' . $this->escape($this->l10n->t('VertragsWerk – Fristen')),
		];

		$showReminder = [
			'first' => $this->settingsService->getUserCalendarReminderFirst($userId),
			'final' => $this->settingsService->getUserCalendarReminderFinal($userId),
		];

		foreach ($this->reminderService->getUpcomingDeadlinesForUser($userId) as $entry) {
			/** @var Contract $contract */
			$contract = $entry['contract'];
			/** @var \DateTime $deadline */
			$deadline = $entry['deadline'];
			$vendor = $this->vendorLine($contract);

			array_push($lines, ...$this->event(
				'contract-' . $contract->getId() . '-deadline',
				$dtstamp,
				$deadline,
				$this->deadlineLabel($contract, $this->contractName($contract)),
				$vendor,
			));

			foreach ($this->reminderService->getReminderDates($contract, $deadline, $userId) as $type => $date) {
				if (!$showReminder[$type]) {
					continue;
				}
				// The reminder event names the date it is about.
				$description = $this->deadlineLabel($contract, $deadline->format('d.m.Y'));
				array_push($lines, ...$this->event(
					'contract-' . $contract->getId() . '-reminder-' . $type,
					$dtstamp,
					$date,
					$this->reminderSummary($contract, $type),
					$vendor === '' ? $description : $description . "\n" . $vendor,
				));
			}
		}

		$lines[] = 'END:VCALENDAR';

		return implode("\r\n", array_map([$this, 'fold'], $lines)) . "\r\n";
	}

	/**
	 * Content lines of one all-day event.
	 *
	 * @return string[]
	 */
	private function event(string $uid, string $dtstamp, \DateTime $date, string $summary, string $description): array {
		$lines = [
			'BEGIN:VEVENT',
			'UID:' . $uid . '@nc_vertragswerk',
			'DTSTAMP:' . $dtstamp,
			// All-day event (VALUE=DATE, no time component).
			'DTSTART;VALUE=DATE:' . $date->format('Ymd'),
			'SUMMARY:' . $this->escape($summary),
		];
		if ($description !== '') {
			$lines[] = 'DESCRIPTION:' . $this->escape($description);
		}
		// Passive marker — must not block free/busy time in the calendar.
		$lines[] = 'TRANSP:TRANSPARENT';
		$lines[] = 'END:VEVENT';
		return $lines;
	}

	/**
	 * The deadline kind plus a value (contract name or date). For auto-renewal
	 * contracts the date is the cancellation deadline; for fixed-term ones it is
	 * the contract end — matching exactly what the reminders are about.
	 */
	private function deadlineLabel(Contract $contract, string $value): string {
		if ($contract->getContractType() === 'auto_renewal') {
			return $this->l10n->t('Kündigungsfrist: %s', [$value]);
		}
		return $this->l10n->t('Vertragsende: %s', [$value]);
	}

	private function reminderSummary(Contract $contract, string $type): string {
		$name = $this->contractName($contract);
		return $type === 'final'
			? $this->l10n->t('Letzte Erinnerung: %s', [$name])
			: $this->l10n->t('Erste Erinnerung: %s', [$name]);
	}

	private function contractName(Contract $contract): string {
		return $contract->getName() !== '' ? $contract->getName() : $this->l10n->t('Vertrag');
	}

	private function vendorLine(Contract $contract): string {
		$vendor = $contract->getVendor();
		if ($vendor !== null && $vendor !== '') {
			return $this->l10n->t('Vertragspartner: %s', [$vendor]);
		}
		return '';
	}

	/**
	 * Escape a text value per RFC 5545 §3.3.11 (backslash, semicolon, comma and
	 * newlines). Order matters: backslashes first.
	 */
	private function escape(string $value): string {
		$value = str_replace('\\', '\\\\', $value);
		$value = str_replace(["\r\n", "\n", "\r"], '\\n', $value);
		$value = str_replace(';', '\\;', $value);
		$value = str_replace(',', '\\,', $value);
		return $value;
	}

	/**
	 * Fold content lines longer than 75 octets by inserting CRLF + a single
	 * space, as required by RFC 5545 §3.1. Folds on octet boundaries but never
	 * inside a multi-byte UTF-8 character, per §3.1's guidance — splitting mid-
	 * character (common with German umlauts) would leave an invalid byte
	 * sequence on either side of the fold.
	 */
	private function fold(string $line): string {
		if (strlen($line) <= 75) {
			return $line;
		}
		$folded = '';
		$current = '';
		foreach (mb_str_split($line) as $char) {
			if (strlen($current) + strlen($char) > 75) {
				$folded .= $current . "\r\n ";
				$current = '';
			}
			$current .= $char;
		}
		return $folded . $current;
	}
}
