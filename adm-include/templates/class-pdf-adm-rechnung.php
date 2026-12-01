<?php
/**
 * Rechnungen des Admidio-Plugins Mitgliedsbeitrag (Beitrag und Arbeitsdienst).
 *
 * Die Daten liefert das Plugin über \Plugins\MembershipFee\classes\Invoices\InvoicePdfData::load($nr)
 * (neutrales Array, siehe dort). Das Template liest keine Tabellen des Plugins.
 *
 * Zahlart:
 *  - SEPA: kein Zahlungsziel, kein Überweisungsblock und kein QR-Code; der Text kündigt den Einzug an
 *    („Eine Überweisung ist nicht notwendig.“).
 *  - MAN:  Überweisungsblock mit Vereins-IBAN, Zahlungsfrist, Verwendungszweck und EPC-QR-Code.
 * Storniert: eigene Datei rechnung_<nr>_storniert.pdf mit Vermerk; die ausgestellte Datei bleibt.
 * Stornorechnung: eigener Beleg storno_<stornonummer>.pdf (adm_storno_beitrag, adm_storno_arbeitsdienst).
 * Mahnung (nach Rücklastschrift): mahnung_<nr>.pdf (adm_mahnung_beitrag, adm_mahnung_arbeitsdienst), Überweisung mit Frist.
 *
 * Siehe KONZEPT-ADMIDIO-RECHNUNGEN.md, Abschnitt 7, und docs/konzept-rechnungen-pdf.md des Plugins.
 *
 * @package WordPress Plugin Template/Admidio
 */

if (!defined('TC_LIB_PDF_BOOTSTRAPPED')) {
	exit;
}

require_once TC_LIB_PDF_DIR . '/include/class-pdf-rechnung-base.php';

/**
 * Beitragsrechnung (Nummernkreis B).
 */
class PdfAdmRechnungBeitrag extends PdfRechnungBase {

	/** Buchungskreis des Templates (mf = Mitgliedsbeitrag, ad = Arbeitsdienst). */
	protected const KIND = 'mf';

	/** Unterordner der Ablage. */
	protected const FOLDER = 'beitrag';

	/** @var array<string, mixed> Daten aus InvoicePdfData::load() */
	protected array $invoice = [];

	protected function loadData(): void {
		$nr = (string) $this->getUrl('nr', '');
		if (!preg_match('/^\d{4}-(B|AD)-\d{4,}$/', $nr)) {
			PdfRuntime::platform()->fail('Ungültige Rechnungsnummer', 404);
		}
		$data = $this->fetchInvoice($nr);
		if ($data === null || ($data['kind'] ?? '') !== static::KIND) {
			PdfRuntime::platform()->fail('Rechnung nicht gefunden', 404);
		}
		$this->invoice = $data;
		$cancelled     = ($data['status'] ?? '') === 'storniert';

		$platform = PdfRuntime::platform();
		$address  = method_exists($platform, 'getAddressData') ? $platform->getAddressData() : [];
		$creditor = (array) ($data['creditor'] ?? []);
		$address['iban_verein'] = (string) ($creditor['iban'] ?? '');
		$address['bic_verein']  = (string) ($creditor['bic'] ?? '');
		$address['bank_verein'] = (string) ($creditor['bank'] ?? '');
		$this->setAddressdata($address);

		$this->createStorageFolder(static::FOLDER);
		$this->setFileName('rechnung_' . $nr . ($cancelled ? '_storniert' : '') . '.pdf');

		$recipient = (array) ($data['recipient'] ?? []);
		$formdata  = [
			'first_name'      => (string) ($recipient['first_name'] ?? ''),
			'last_name'       => (string) ($recipient['last_name'] ?? ''),
			'street'          => (string) ($recipient['street'] ?? ''),
			'zip'             => (string) ($recipient['zip'] ?? ''),
			'city'            => (string) ($recipient['city'] ?? ''),
			// keine E-Mail-Adresse im Anschriftenfeld des Briefs
			'email'           => '',
			'rechnung_anrede' => (string) ($recipient['salutation'] ?? ''),
			'rechnungsnummer' => $nr,
			'created_at'      => (string) $data['invoice_date'] . ' 12:00:00',
		];
		if (!$this->isSepa() && (string) ($data['due_date'] ?? '') !== '') {
			$formdata['zahlungsfrist_original'] = $this->dmy((string) $data['due_date']);
		}

		$formdata = $this->prepareRechnung($formdata, $this->documentType());

		// Posten: stornierte Positionen mit Vermerk und 0,00 €
		$posten = [];
		$sum    = 0.0;
		foreach ((array) ($data['positions'] ?? []) as $position) {
			// eine Zeile je Posten: die Spalte Bezeichnung bricht nicht sauber um
			$label = mb_strimwidth((string) $position['label'], 0, 40, '…');
			if (!empty($position['cancelled'])) {
				$posten[] = $this->posten($label . ' (storniert am ' . $this->dmy((string) $position['cancel_date']) . ')', '', '', 0.0);
				continue;
			}
			$amount   = round((float) $position['amount'], 2);
			$sum     += $amount;
			$posten[] = $this->posten($label, '', '', $amount);
		}
		$formdata['rechnungsposten'] = $posten;
		$formdata['netto']           = round($sum, 2);
		$formdata['brutto']          = round($sum, 2);
		$formdata['texts_before']    = $this->textsBefore();
		$formdata['text_below']      = $this->rechnungTextBelow($formdata);

		if ($cancelled) {
			$reason = trim((string) ($data['cancel_reason'] ?? ''));
			// kurzer Vermerk ueber der Rechnungsnummer (die Zeile teilt sich den Platz mit Ort und Datum)
			$formdata['text_zahlungserinnerung'] = 'STORNIERT';
			$formdata['text_below'] = 'Diese Rechnung wurde am ' . $this->dmy((string) $data['cancel_date']) . ' storniert'
				. ($reason !== '' ? ' (' . $reason . ')' : '') . '. Eine Zahlung ist nicht mehr erforderlich.';
		}

		$this->setFormdata($formdata);
	}

	/**
	 * Daten aus dem Plugin Mitgliedsbeitrag laden (im laufenden Request ist es schon geladen).
	 *
	 * @return array<string, mixed>|null
	 */
	protected function fetchInvoice(string $nr): ?array {
		$class = '\Plugins\MembershipFee\classes\Invoices\InvoicePdfData';
		if (!class_exists($class)) {
			$platform = PdfRuntime::platform();
			$dir      = method_exists($platform, 'getMembershipFeeDir') ? $platform->getMembershipFeeDir() : '';
			$common   = $dir . '/system/common_function.php';
			if ($dir === '' || !is_file($common)) {
				$platform->fail('Plugin Mitgliedsbeitrag nicht gefunden (membershipfee_dir in der config.php unter adm_my_files/plugins/wp-tc-lib-pdf prüfen)');
			}
			require_once $common;
		}
		if (!class_exists($class)) {
			PdfRuntime::platform()->fail('Plugin Mitgliedsbeitrag ohne Rechnungen (Version 6.5.0 oder neuer nötig)');
		}
		$data = $class::load($nr);
		return is_array($data) ? $data : null;
	}

	protected function isSepa(): bool {
		return ($this->invoice['method'] ?? '') === 'SEPA';
	}

	protected function documentType(): string {
		return 'Rechnung Mitgliedsbeitrag';
	}

	/**
	 * Einleitung über den Posten.
	 *
	 * @return array<int, string>
	 */
	protected function textsBefore(): array {
		$texts = [];
		if (!empty($this->invoice['admission'])) {
			$texts[] = 'für Ihre Aufnahme in den Verein berechnen wir Ihnen:';
		} else {
			$texts[] = 'für das Beitragsjahr ' . (int) $this->invoice['year'] . ' berechnen wir Ihnen:';
		}
		$memberNumber = trim((string) ($this->invoice['recipient']['member_number'] ?? ''));
		if ($memberNumber !== '') {
			array_unshift($texts, 'Mitgliedsnummer: ' . $memberNumber);
		}
		return $texts;
	}

	/**
	 * Text unter dem Rechnungsblock: Lastschrift-Ankündigung oder Zahlungsaufforderung.
	 *
	 * @param array<string, mixed> $formdata
	 */
	protected function rechnungTextBelow(array $formdata): string {
		$brutto = $this->formatBetrag((float) ($formdata['brutto'] ?? 0));
		if ($this->isSepa()) {
			$due      = (string) ($this->invoice['due_date'] ?? '');
			$when     = $due !== '' ? 'am ' . $this->dmy($due) : 'zum nächsten Einzugstermin';
			$iban     = (string) ($this->invoice['iban_masked'] ?? '');
			$mandate  = (string) ($this->invoice['mandate_id'] ?? '');
			$creditor = (string) ($this->invoice['creditor']['creditor_id'] ?? '');
			return "Der Rechnungsbetrag von {$brutto} wird {$when} per SEPA-Lastschrift"
				. ($iban !== '' ? " von Ihrem Konto {$iban}" : '') . ' eingezogen'
				. ($mandate !== '' ? "\n(Mandatsreferenz {$mandate}" . ($creditor !== '' ? ", Gläubiger-ID {$creditor}" : '') . ')' : '')
				. ".\nEine Überweisung ist nicht notwendig. Bitte sorgen Sie für ausreichende Deckung Ihres Kontos.";
		}
		$frist = (string) ($formdata['zahlungsfrist'] ?? '');
		return "Bitte überweisen Sie den Rechnungsbetrag von {$brutto} bis zum {$frist} unter Angabe der Rechnungsnummer "
			. 'auf das oben angegebene Konto.';
	}

	/**
	 * Lastschrift und Storno: ohne den Überweisungsblock oben rechts (IBAN, Frist, Verwendungszweck, QR-Code).
	 */
	protected function renderRechnungSeite(): float {
		if (!$this->isSepa() && ($this->invoice['status'] ?? '') !== 'storniert') {
			return parent::renderRechnungSeite();
		}
		$title = (string) $this->getAddress('header_name', $this->getAddress('name_verein', ''));
		$url   = (string) $this->getAddress('url_verein', '');
		$this->setHeaderText($title, $url, $url);

		$this->addPage();
		$this->add_adress_field();
		$this->add_falzmarken();
		$this->add_absender();
		$y = $this->add_anschreiben_rechnung(static::ANSCHREIBEN_Y);
		$y += static::ROW_HEIGHT * 0.5;
		return $this->add_rechnung_block($y);
	}

	protected function dmy(string $date): string {
		$value = DateTimeImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10));
		return $value ? $value->format('d.m.Y') : $date;
	}
}

/**
 * Rechnung Ersatzbeitrag Arbeitsdienst (Nummernkreis AD) mit Soll, Ist, Fehlstunden und Einsätzen.
 */
class PdfAdmRechnungArbeitsdienst extends PdfAdmRechnungBeitrag {

	protected const KIND = 'ad';

	protected const FOLDER = 'arbeitsdienst';

	/** Höchstzahl der aufgeführten Einsätze (eine Seite). */
	protected const MAX_ENTRIES = 12;

	protected function documentType(): string {
		return 'Rechnung Arbeitsdienst';
	}

	protected function textsBefore(): array {
		$texts = [];
		$memberNumber = trim((string) ($this->invoice['recipient']['member_number'] ?? ''));
		if ($memberNumber !== '') {
			$texts[] = 'Mitgliedsnummer: ' . $memberNumber;
		}
		$texts[] = 'für das Leistungsjahr ' . (int) $this->invoice['year'] . ' berechnen wir Ihnen den Ersatzbeitrag für nicht geleistete Arbeitsstunden:';
		return $texts;
	}

	protected function render(): void {
		$y    = $this->renderRechnungSeite();
		$work = $this->invoice['work'] ?? null;
		if (!is_array($work)) {
			return;
		}
		$hours = static fn (float $value): string => rtrim(rtrim(number_format($value, 2, ',', ''), '0'), ',') . ' h';
		$y = $this->add_Zeile(25, $y, static::ROW_HEIGHT, 75, 30, 30, 30, 'Arbeitsdienst ' . (int) $this->invoice['year'], 'Soll', 'Ist', 'Fehlstunden', 230);
		$y = $this->add_Zeile(25, $y, static::ROW_HEIGHT, 75, 30, 30, 30, 'Stundensatz ' . $this->formatBetrag((float) $work['rate']),
			$hours((float) $work['target']), $hours((float) $work['done']), $hours((float) $work['missing']), 255);

		$entries = (array) ($work['entries'] ?? []);
		if ($entries === []) {
			return;
		}
		$y += static::ROW_HEIGHT * 0.5;
		$y = $this->add_Zeile(25, $y, static::ROW_HEIGHT, 30, 105, 0, 30, 'Datum', 'Einsatz', '', 'Stunden', 230);
		foreach (array_slice($entries, 0, static::MAX_ENTRIES) as $entry) {
			$y = $this->add_Zeile(25, $y, static::ROW_HEIGHT, 30, 105, 0, 30, $this->dmy((string) $entry['date']),
				mb_strimwidth((string) $entry['activity'], 0, 60, '…'), '', $hours((float) $entry['hours']), 255);
		}
		if (count($entries) > static::MAX_ENTRIES) {
			$this->add_Zeile(25, $y, static::ROW_HEIGHT, 30, 105, 0, 30, '', '… und ' . (count($entries) - static::MAX_ENTRIES) . ' weitere Einsätze', '', '', 255);
		}
	}
}

/**
 * Stornorechnung zu einer Rechnung des Plugins Mitgliedsbeitrag (eigener Beleg, die Rechnung bleibt unverändert).
 *
 * Daten aus InvoicePdfData::load() (Plugin ab 7.0.0): $data['stornos'] = [Nummer => ['number', 'date' (Y-m-d), 'reason',
 * 'positions' => [['label', 'amount'], …]], …]; gewählt wird über den URL-Parameter snr (ohne snr die letzte).
 * Einzeln als $data['storno'] geht ebenfalls. Ohne beides (Plugin vor 7.0.0) gelten die stornierten Positionen der
 * Rechnung sowie cancel_date und cancel_reason; die Nummer kommt dann aus snr, sonst "<nr>-S".
 */
trait PdfAdmStornoTrait {

	protected function loadData(): void {
		parent::loadData();

		$data   = $this->invoice;
		$storno = is_array($data['storno'] ?? null) ? $data['storno'] : [];
		if ($storno === [] && is_array($data['stornos'] ?? null) && $data['stornos'] !== []) {
			$snr = (string) $this->getUrl('snr', '');
			if ($snr !== '' && !isset($data['stornos'][$snr])) {
				PdfRuntime::platform()->fail('Stornorechnung nicht gefunden', 404);
			}
			$storno = (array) ($snr !== '' ? $data['stornos'][$snr] : end($data['stornos']));
		}
		$source = isset($storno['positions']) && is_array($storno['positions'])
			? $storno['positions']
			: array_filter((array) ($data['positions'] ?? []), static fn (array $position): bool => !empty($position['cancelled']));

		$posten = [];
		$sum    = 0.0;
		foreach ($source as $position) {
			$amount   = round((float) ($position['amount'] ?? 0), 2);
			$sum     += $amount;
			// eine Zeile je Posten: die Spalte Bezeichnung bricht nicht sauber um
			$posten[] = $this->posten(mb_strimwidth((string) ($position['label'] ?? ''), 0, 40, '…'), '', '', $amount);
		}
		if ($posten === []) {
			PdfRuntime::platform()->fail('Die Rechnung hat keine stornierten Positionen', 404);
		}

		$formdata = $this->getAllFormdata();
		$formdata['rechnungsposten']         = $posten;
		$formdata['netto']                   = round($sum, 2);
		$formdata['brutto']                  = round($sum, 2);
		$formdata['text_zahlungserinnerung'] = '';
		// Teilstorno: weniger als der Rechnungsbetrag (mfi_amount = Betrag der ausgestellten Rechnung)
		$formdata['storno_teilweise'] = abs(round($sum, 2)) < abs(round((float) ($data['amount'] ?? $sum), 2)) - 0.004;

		$optional = static fn (mixed $value): ?string => is_scalar($value) && trim((string) $value) !== '' ? (string) $value : null;
		$formdata = $this->prepareStorno(
			$formdata,
			'Stornorechnung ' . substr($this->documentType(), strlen('Rechnung ')),
			$optional($storno['number'] ?? null),
			$optional($storno['date'] ?? ($data['cancel_date'] ?? null)),
			$optional($storno['reason'] ?? ($data['cancel_reason'] ?? null)),
		);

		$memberNumber = trim((string) ($data['recipient']['member_number'] ?? ''));
		if ($memberNumber !== '') {
			array_unshift($formdata['texts_before'], 'Mitgliedsnummer: ' . $memberNumber);
		}

		$this->setFormdata($formdata);
		$this->setFileName($this->stornoDateiname('storno'));
	}

	/**
	 * Nur die Briefseite; beim Arbeitsdienst ohne Soll/Ist und Einsätze.
	 */
	protected function render(): void {
		$this->renderRechnungSeite();
	}

	/**
	 * Ohne Überweisungsblock und ohne Lastschrift-Ankündigung.
	 */
	protected function renderRechnungSeite(): float {
		return PdfRechnungBase::renderRechnungSeite();
	}
}

/**
 * Stornorechnung Mitgliedsbeitrag.
 */
class PdfAdmStornoBeitrag extends PdfAdmRechnungBeitrag {
	use PdfAdmStornoTrait;
}

/**
 * Stornorechnung Arbeitsdienst.
 */
class PdfAdmStornoArbeitsdienst extends PdfAdmRechnungArbeitsdienst {
	use PdfAdmStornoTrait;
}

/**
 * Mahnung zu einer Rechnung des Plugins Mitgliedsbeitrag, z. B. nach einer Rücklastschrift: offener Betrag der
 * Rechnung (wieder offene Positionen und Rücklastschriftgebühr) zur Überweisung mit Frist, Überweisungsblock und
 * QR-Code. Die Rechnung selbst bleibt unverändert.
 *
 * Daten aus InvoicePdfData::load(): dunning_date, dunning_due (Y-m-d, vom Plugin beim Anlegen gesetzt, damit ein
 * erneutes Erzeugen dasselbe Schreiben ergibt), return_debit (Text „Lastschrift zurückgegeben“). Ohne
 * Mahnungsdatum gibt es keine Mahnung (404). Keine Mahngebühr aus den Optionen: Gebühren stehen als Posten in den
 * Daten.
 */
trait PdfAdmMahnungTrait {

	protected function loadData(): void {
		parent::loadData();

		$data = $this->invoice;
		if ((string) ($data['dunning_date'] ?? '') === '') {
			PdfRuntime::platform()->fail('Zu dieser Rechnung gibt es keine Mahnung', 404);
		}
		$nr = (string) ($data['invoice_no'] ?? '');

		$formdata = $this->prepareMahnung($this->getAllFormdata(), 'Mahnung ' . substr($this->documentType(), strlen('Rechnung ')), false, true);
		$formdata['date'] = $this->dmy((string) $data['dunning_date']);
		if ((string) ($data['dunning_due'] ?? '') !== '') {
			$formdata['zahlungsfrist'] = $this->dmy((string) $data['dunning_due']);
		}
		$formdata['label_betrag'] = 'Offener Betrag';
		$formdata['texts_before'] = $this->mahnungTextsBefore($formdata);
		$formdata['text_below']   = $this->mahnungTextBelow($formdata);

		$this->setFormdata($formdata);
		$this->setFileName('mahnung_' . $nr . '.pdf');
	}

	/**
	 * Mahnung immer zur Überweisung (auch zu einer Lastschrift-Rechnung nach Rücklastschrift).
	 */
	protected function isSepa(): bool {
		return false;
	}

	/**
	 * Nach Rücklastschrift: Hinweis auf die zurückgegebene Lastschrift statt „war am … fällig“.
	 *
	 * @param array<string, mixed> $formdata
	 *
	 * @return array<int, string>
	 */
	protected function mahnungTextsBefore(array $formdata): array {
		$nr    = (string) ($formdata['rechnungsnummer'] ?? '');
		$texts = [];
		$memberNumber = trim((string) ($this->invoice['recipient']['member_number'] ?? ''));
		if ($memberNumber !== '') {
			$texts[] = 'Mitgliedsnummer: ' . $memberNumber;
		}
		if (empty($this->invoice['return_debit'])) {
			return array_merge($texts, parent::mahnungTextsBefore($formdata));
		}
		$vom = (string) ($this->invoice['invoice_date'] ?? '') !== '' ? ' vom ' . $this->dmy((string) $this->invoice['invoice_date']) : '';
		// je Zeile ein kurzer Satz: das Anschreiben bricht Zeilen nicht um
		$texts[] = "die Lastschrift zu unserer Rechnung Nr. {$nr}{$vom}";
		$texts[] = 'wurde von Ihrer Bank zurückgegeben.';
		$texts[] = 'Bitte überweisen Sie den offenen Betrag einschließlich der uns entstandenen Gebühren:';
		return $texts;
	}

	/**
	 * Nur die Briefseite (beim Arbeitsdienst ohne Soll/Ist und Einsätze).
	 */
	protected function render(): void {
		$this->renderRechnungSeite();
	}
}

/**
 * Mahnung Mitgliedsbeitrag.
 */
class PdfAdmMahnungBeitrag extends PdfAdmRechnungBeitrag {
	use PdfAdmMahnungTrait;
}

/**
 * Mahnung Arbeitsdienst.
 */
class PdfAdmMahnungArbeitsdienst extends PdfAdmRechnungArbeitsdienst {
	use PdfAdmMahnungTrait;
}
