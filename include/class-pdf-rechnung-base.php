<?php
/**
 * Rechnungsbasis.
 *
 * Gemeinsame Grundlage aller Rechnungs-, Mahnungs- und Storno-Templates. Enthält
 * den Teil, der in jedem Rechnungs-Template identisch ist: Trait-Satz, Aufbau der
 * Seite, Aufbereitung der Standardfelder, die Mahnungs- und die Stornologik.
 *
 * Ein konkretes Template implementiert nur noch loadData(): Rohdaten holen,
 * prepareRechnung() aufrufen, Rechnungsposten und Anschreibentext setzen,
 * Dateinamen setzen. Host-spezifische Aufrufe (WordPress-Optionen, Admidio-
 * Buchungen) gehören in das konkrete Template, nicht hierher.
 *
 * Diese Datei ist Teil der plattformneutralen Engine und darf keine
 * WordPress- oder Admidio-Funktionen aufrufen.
 *
 * @package WordPress Plugin Template/Includes
 */

if (!defined('TC_LIB_PDF_BOOTSTRAPPED')) {
	exit;
}

require_once __DIR__ . '/class-pdf-template.php';
require_once __DIR__ . '/trait-pdf-header-footer.php';
require_once __DIR__ . '/trait-pdf-adress.php';
require_once __DIR__ . '/trait-pdf-falzmarken.php';
require_once __DIR__ . '/trait-pdf-absender.php';
require_once __DIR__ . '/trait-pdf-rechnungsdaten.php';

/**
 * Abstrakte Basis für Rechnungen und Mahnungen im Briefformat.
 *
 * Erwartete Daten (siehe readme.md, Abschnitt Daten-Contract):
 *
 *   addressdata: name_verein, addr_verein, ort_verein, iban_verein, bic_verein,
 *                bank_verein, steuernummer_verein, optional sender, url_verein,
 *                header_name
 *   options:     mahngebuehr (float)
 *   formdata:    rechnungsnummer, brutto, netto, steuer, steuersatz,
 *                rechnung_vorname|first_name, rechnung_name|last_name,
 *                rechnung_strasse|street, rechnung_plz|zip, rechnung_ort|city,
 *                rechnung_email|email, rechnung_anrede, created_at,
 *                zahlungsfrist_original, rechnungsposten[]
 */
abstract class PdfRechnungBase extends PdfTemplate {
	use PdfHeaderFooterTrait;
	use PdfAdressTrait;
	use PdfFalzmarkenTrait;
	use PdfAbsenderTrait;
	use PdfRechnungsdatenTrait;

	/** Zeilenhöhe im Rechnungsblock (mm). Wird auch von PdfRechnungsdatenTrait verwendet. */
	protected const ROW_HEIGHT = 6;

	/** Y-Position, ab der das Anschreiben beginnt (mm). */
	protected const ANSCHREIBEN_Y = 105.0;

	/** Standard-Zahlungsziel, wenn die Rohdaten keines liefern. */
	protected const ZAHLUNGSZIEL = '+7 days';

	/** Rücksendehinweis über dem Anschriftenfeld. */
	protected const RETURNME = 'falls unzustellbar, bitte zurück';

	/**
	 * Konstruktor.
	 *
	 * initializeUrlData() bleibt hier, bis die Registry die URL-Daten setzt
	 * (siehe KONZEPT-PLATTFORM.md, Phase 2).
	 */
	public function __construct() {
		parent::__construct();
		$this->enableDefaultPageContent(true);
		$this->initializeUrlData();
	}

	// -----------------------------------------------------------------------
	// Seitenaufbau
	// -----------------------------------------------------------------------

	/**
	 * Eine Rechnungsseite rendern.
	 *
	 * Templates mit mehreren Rechnungen in einem Dokument rufen
	 * renderRechnungSeite() je Datensatz auf und überschreiben render().
	 *
	 * @return void
	 */
	protected function render(): void {
		$this->renderRechnungSeite();
	}

	/**
	 * Eine vollständige Rechnungsseite aus den aktuellen formdata aufbauen.
	 *
	 * @return float Y-Position unterhalb des Rechnungsblocks (mm).
	 */
	protected function renderRechnungSeite(): float {
		$title = (string) $this->getAddress('header_name', $this->getAddress('name_verein', ''));
		$url   = (string) $this->getAddress('url_verein', '');
		$this->setHeaderText($title, $url, $url);

		$this->addPage();
		$this->add_adress_field();
		$this->add_falzmarken();
		$this->add_absender();
		// Stornorechnung: kein Überweisungsblock (IBAN, Frist, Verwendungszweck, QR-Code)
		if (!$this->getForm('storno', false)) {
			$this->add_rechnungsdaten();
		}
		$y = $this->add_anschreiben_rechnung(static::ANSCHREIBEN_Y);
		$y += static::ROW_HEIGHT * 0.5;
		return $this->add_rechnung_block($y);
	}

	// -----------------------------------------------------------------------
	// Datenaufbereitung Rechnung
	// -----------------------------------------------------------------------

	/**
	 * Standardfelder einer Rechnung aus den Rohdaten ableiten.
	 *
	 * Setzt documenttype, Empfängerfelder, Rücksendehinweis, Absender,
	 * Rechnungsdatum, Zahlungsfrist, Steuer-Bezeichnung und text_below.
	 * Rechnungsposten und texts_before setzt das konkrete Template danach.
	 *
	 * Empfängerfelder werden bevorzugt aus den rechnung_*-Keys gelesen
	 * (WordPress-Formulare), sonst aus den neutralen Keys (first_name, …).
	 *
	 * @param array<string, mixed> $formdata     Rohdaten.
	 * @param string               $documenttype z. B. 'Rechnung Erlaubnisschein'.
	 *
	 * @return array<string, mixed> Aufbereitete formdata.
	 */
	protected function prepareRechnung(array $formdata, string $documenttype): array {
		$formdata['documenttype'] = $documenttype;

		$formdata['first_name'] = (string) ($formdata['rechnung_vorname'] ?? $formdata['first_name'] ?? '');
		$formdata['last_name']  = (string) ($formdata['rechnung_name']    ?? $formdata['last_name']  ?? '');
		$formdata['street']     = (string) ($formdata['rechnung_strasse'] ?? $formdata['street']     ?? '');
		$formdata['zip']        = (string) ($formdata['rechnung_plz']     ?? $formdata['zip']        ?? '');
		$formdata['city']       = (string) ($formdata['rechnung_ort']     ?? $formdata['city']       ?? '');
		$formdata['email']      = (string) ($formdata['rechnung_email']   ?? $formdata['email']      ?? '');

		// Die Traits lesen Anrede und Namen über die rechnung_*-Keys.
		$formdata['rechnung_vorname'] = $formdata['first_name'];
		$formdata['rechnung_name']    = $formdata['last_name'];

		$formdata['returnme'] = $formdata['returnme'] ?? static::RETURNME;

		$name = (string) $this->getAddress('name_verein', '');
		$addr = (string) $this->getAddress('addr_verein', '');
		$city = (string) $this->getAddress('ort_verein', '');
		// leere Teile weglassen (z. B. Verein ohne Postanschrift in den Einstellungen)
		$formdata['sender'] = $this->getAddress('sender', implode(', ', array_filter([$name, $addr, $city], static fn (string $part): bool => trim($part) !== '')));

		$created = $this->localDateTime($formdata['created_at'] ?? null);
		$formdata['date'] = ($created ?? $this->now())->format('d.m.Y');

		// Ohne vorgegebene Frist: Rechnungsdatum + Zahlungsziel (nicht heute +
		// Zahlungsziel, sonst verschiebt sich die Frist bei jedem Neuerzeugen).
		$formdata['zahlungsfrist'] = $formdata['zahlungsfrist_original']
			?? ($created ?? $this->now())->modify(static::ZAHLUNGSZIEL)->format('d.m.Y');

		if (($formdata['steuersatz'] ?? 0) > 0) {
			$formdata['bezeichnung_steuer'] = 'Umsatzsteuer ' . $formdata['steuersatz'] . '%';
		}

		$formdata['text_below'] = $this->rechnungTextBelow($formdata);

		return $formdata;
	}

	/**
	 * Text unter dem Rechnungsblock. Überschreiben für abweichende Hinweise.
	 *
	 * @param array<string, mixed> $formdata Aufbereitete formdata.
	 *
	 * @return string
	 */
	protected function rechnungTextBelow(array $formdata): string {
		$brutto = $this->formatBetrag((float) ($formdata['brutto'] ?? 0));
		$frist  = (string) ($formdata['zahlungsfrist'] ?? '');

		$text  = "Der Rechnungsbetrag von {$brutto} ist spätestens zum {$frist} fällig. ";
		$text .= "\nNach § 286 Abs. 3 BGB tritt Verzug auch ohne Mahnung ein, wenn die Zahlung nicht "
			. 'innerhalb von 30 Tagen erfolgt. Soweit nicht anders angegeben, entspricht das '
			. 'Rechnungsdatum dem Leistungsdatum.';

		return $text;
	}

	// -----------------------------------------------------------------------
	// Datenaufbereitung Mahnung
	// -----------------------------------------------------------------------

	/**
	 * Aus einer bereits aufbereiteten Rechnung eine Mahnung ableiten.
	 *
	 * Setzt documenttype, Briefdatum (heute, Vereinszeitzone), neue Zahlungsfrist (heute +
	 * ZAHLUNGSZIEL), Zahlungserinnerungs-Überschrift,
	 * Mahngebühr (einfach oder doppelt bei zweiter Mahnung, aus Option
	 * 'mahngebuehr'), erhöht brutto entsprechend und ersetzt texts_before
	 * und text_below.
	 *
	 * Ist der Bruttobetrag 0,00, bleiben die Daten unverändert; das Dokument
	 * wird dann als normale Rechnung gerendert (bisheriges Verhalten).
	 *
	 * @param array<string, mixed> $formdata        Aufbereitete Rechnungsdaten.
	 * @param string               $documenttype    z. B. 'Mahnung Erlaubnisschein'.
	 * @param bool|null            $zweiteMahnung   null = URL-Parameter 'zweitemahnung' auswerten.
	 * @param bool|null            $ohneMahngebuehr null = URL-Parameter 'ohnemahngebuehr' auswerten.
	 *
	 * @return array<string, mixed>
	 */
	protected function prepareMahnung(
		array $formdata,
		string $documenttype,
		?bool $zweiteMahnung = null,
		?bool $ohneMahngebuehr = null,
	): array {
		if ($this->formatBetrag((float) ($formdata['brutto'] ?? 0)) === $this->formatBetrag(0.0)) {
			return $formdata;
		}

		$zweiteMahnung   ??= ($this->getUrl('zweitemahnung', '') !== '');
		$ohneMahngebuehr ??= ($this->getUrl('ohnemahngebuehr', '') !== '');

		$formdata['documenttype']  = $documenttype;

		// Die Mahnung ist ein neues Schreiben: Briefdatum heute, neue Frist ab
		// heute. Die ursprüngliche Fälligkeit bleibt in zahlungsfrist_original
		// und erscheint im Anschreiben ("war am … fällig").
		$formdata['date']          = $this->now()->format('d.m.Y');
		$formdata['zahlungsfrist'] = $this->now()->modify(static::ZAHLUNGSZIEL)->format('d.m.Y');

		$formdata['text_zahlungserinnerung'] = $zweiteMahnung ? '2. Zahlungserinnerung' : 'Zahlungserinnerung';

		$gebuehr = (float) $this->getOption('mahngebuehr', 0.0);
		if ($gebuehr < 0.005) {
			$ohneMahngebuehr = true;
		}

		if ($ohneMahngebuehr) {
			$formdata['mahngebuehr'] = 0.0;
		} else {
			$formdata['mahngebuehr'] = $zweiteMahnung ? $gebuehr * 2 : $gebuehr;
			$formdata['brutto'] = (float) ($formdata['brutto'] ?? 0) + $formdata['mahngebuehr'];
		}

		$formdata['texts_before'] = $this->mahnungTextsBefore($formdata);
		$formdata['text_below']   = $this->mahnungTextBelow($formdata);

		return $formdata;
	}

	/**
	 * Anschreiben der Mahnung (Zeilen vor dem Rechnungsblock).
	 *
	 * @param array<string, mixed> $formdata Aufbereitete Mahnungsdaten.
	 *
	 * @return array<int, string>
	 */
	protected function mahnungTextsBefore(array $formdata): array {
		$nr    = (string) ($formdata['rechnungsnummer'] ?? '');
		$frist = (string) ($formdata['zahlungsfrist_original'] ?? '');

		$texts = [
			"die Bezahlung der Rechnung Nr. {$nr} war am {$frist} fällig.",
			'Leider konnten wir bisher keinen Zahlungseingang verbuchen. ',
		];

		if ((float) ($formdata['mahngebuehr'] ?? 0) > 0.0) {
			$texts[] = 'Aufgrund der uns zusätzlich entstehenden Kosten und Aufwände sehen wir uns leider';
			$texts[] = 'gezwungen Mahngebühren in Rechnung zu stellen. Der offene Betrag setzt sich wie';
			$texts[] = 'folgt zusammen: ';
		}

		return $texts;
	}

	/**
	 * Text unter dem Rechnungsblock der Mahnung.
	 *
	 * @param array<string, mixed> $formdata Aufbereitete Mahnungsdaten.
	 *
	 * @return string
	 */
	protected function mahnungTextBelow(array $formdata): string {
		$brutto = $this->formatBetrag((float) ($formdata['brutto'] ?? 0));
		$frist  = (string) ($formdata['zahlungsfrist'] ?? '');

		$text  = "Der offene Betrag von {$brutto} ist spätestens zum {$frist} fällig.";
		$text .= "\nSollte bis dahin kein Zahlungseingang erfolgen, müssten wir weitere Schritte prüfen.";
		$text .= "\nFalls Sie die Zahlung bereits veranlasst haben, betrachten Sie dieses Schreiben bitte als gegenstandslos.";

		return $text;
	}

	// -----------------------------------------------------------------------
	// Datenaufbereitung Stornorechnung
	// -----------------------------------------------------------------------

	/**
	 * Aus einer bereits aufbereiteten Rechnung eine Stornorechnung ableiten.
	 *
	 * Die Stornorechnung ist ein eigener Beleg mit eigener Nummer; die
	 * Originalrechnung bleibt unverändert. Alle Beträge (Posten, Versand,
	 * Rabatt, Netto, Steuer je Satz, Brutto) werden mit umgekehrtem Vorzeichen
	 * ausgewiesen, Versand und Rabatt als eigene Posten. Es gibt keinen
	 * Überweisungsblock und keine Mahngebühr.
	 *
	 * Nummer, Datum und Grund: Parameter, sonst formdata (stornonummer,
	 * storno_datum, storno_grund), sonst die signierten URL-Parameter snr,
	 * sdatum, grund. Ohne Nummer gilt "<Rechnungsnummer>-S"; der Host sollte
	 * eine eigene Nummer aus seinem Nummernkreis liefern. Ohne Datum gilt heute
	 * (Vereinszeitzone). Datum als Y-m-d oder d.m.Y.
	 *
	 * Teilstorno: formdata['storno_teilweise'] = true, wenn nur einzelne Posten der
	 * Rechnung storniert werden; die Texte sagen dann, dass die übrigen Posten bestehen
	 * bleiben (statt „Die Rechnung ist gegenstandslos“).
	 *
	 * @param array<string, mixed> $formdata     Aufbereitete Rechnungsdaten (nach prepareRechnung()).
	 * @param string               $documenttype z. B. 'Stornorechnung Erlaubnisschein'.
	 * @param string|null          $stornonummer
	 * @param string|null          $stornodatum
	 * @param string|null          $grund
	 *
	 * @return array<string, mixed>
	 */
	protected function prepareStorno(
		array $formdata,
		string $documenttype,
		?string $stornonummer = null,
		?string $stornodatum = null,
		?string $grund = null,
	): array {
		$nr = (string) ($formdata['rechnungsnummer'] ?? '');

		$stornonummer = trim($stornonummer ?? (string) ($formdata['stornonummer'] ?? $this->getUrl('snr', '')));
		if ($stornonummer === '') {
			$stornonummer = $nr . '-S';
		}
		$stornodatum = trim($stornodatum ?? (string) ($formdata['storno_datum'] ?? $this->getUrl('sdatum', '')));
		$grund       = trim($grund ?? (string) ($formdata['storno_grund'] ?? $this->getUrl('grund', '')));

		$formdata['storno']                   = true;
		$formdata['documenttype']             = $documenttype;
		$formdata['original_rechnungsnummer'] = $nr;
		$formdata['original_date']            = (string) ($formdata['date'] ?? '');
		$formdata['stornonummer']             = $stornonummer;
		$formdata['storno_grund']             = $grund;
		$formdata['date']                     = ($this->parseDatum($stornodatum) ?? $this->now())->format('d.m.Y');
		$formdata['dokument_titel']           = "Stornorechnung Nr. {$stornonummer} zur Rechnung Nr. {$nr}";
		$formdata['label_betrag']             = 'Stornobetrag';
		$formdata['text_zahlungserinnerung']  = '';
		$formdata['mahngebuehr']              = 0.0;

		// Posten mit umgekehrtem Vorzeichen; Text-Preise (z. B. 'inkl.') bleiben
		$posten = [];
		foreach ((array) ($formdata['rechnungsposten'] ?? []) as $zeile) {
			$zeile['einzelpreis'] = $this->negiere($zeile['einzelpreis'] ?? '');
			$zeile['gesamtpreis'] = $this->negiere($zeile['gesamtpreis'] ?? '');
			$posten[] = $zeile;
		}
		$versand = (float) ($formdata['preis_versand_netto'] ?? 0);
		if ($versand > 0) {
			$posten[] = $this->posten('Druck-/Versandkostenpauschale', '', '', -$versand);
			$formdata['preis_versand_netto'] = 0.0;
		}
		$rabatt = (float) ($formdata['rabatt_netto'] ?? 0);
		if ($rabatt > 0) {
			$code     = trim((string) ($formdata['rabattcode'] ?? ''));
			$posten[] = $this->posten('Rabatt' . ($code !== '' ? " ({$code})" : ''), '', '', $rabatt);
			$formdata['rabatt_netto'] = 0.0;
		}
		$formdata['rechnungsposten'] = $posten;

		foreach (['netto', 'steuer', 'brutto'] as $key) {
			if (isset($formdata[$key]) && is_numeric($formdata[$key])) {
				$formdata[$key] = $this->negiere((float) $formdata[$key]);
			}
		}
		if (isset($formdata['steuer_je_satz']) && is_array($formdata['steuer_je_satz'])) {
			foreach ($formdata['steuer_je_satz'] as $satz => $betrag) {
				if (is_numeric($betrag)) {
					$formdata['steuer_je_satz'][$satz] = $this->negiere((float) $betrag);
				}
			}
		}

		$formdata['texts_before'] = $this->stornoTextsBefore($formdata);
		$formdata['text_below']   = $this->stornoTextBelow($formdata);

		return $formdata;
	}

	/**
	 * Anschreiben der Stornorechnung (Zeilen vor dem Rechnungsblock).
	 *
	 * @param array<string, mixed> $formdata Aufbereitete Stornodaten.
	 *
	 * @return array<int, string>
	 */
	protected function stornoTextsBefore(array $formdata): array {
		$nr    = (string) ($formdata['original_rechnungsnummer'] ?? '');
		$datum = (string) ($formdata['original_date'] ?? '');
		$grund = (string) ($formdata['storno_grund'] ?? '');

		// Das Anschreiben setzt jede Zeile mit fester Höhe: keine Zeile darf umbrechen,
		// deshalb der Grund in einer eigenen, gekürzten Zeile.
		$vom = $datum !== '' ? " vom {$datum}" : '';
		if (!empty($formdata['storno_teilweise'])) {
			$texts = ["hiermit stornieren wir einzelne Posten unserer Rechnung Nr. {$nr}{$vom}."];
		} else {
			$texts = ["hiermit stornieren wir unsere Rechnung Nr. {$nr}{$vom}."];
		}
		if ($grund !== '') {
			$texts[] = 'Grund: ' . mb_strimwidth($grund, 0, 70, '…');
		}
		$texts[] = !empty($formdata['storno_teilweise'])
			? 'Folgende Posten werden aufgehoben:'
			: 'Die Rechnung wird mit folgenden Beträgen aufgehoben:';

		return $texts;
	}

	/**
	 * Text unter dem Rechnungsblock der Stornorechnung.
	 *
	 * @param array<string, mixed> $formdata Aufbereitete Stornodaten.
	 *
	 * @return string
	 */
	protected function stornoTextBelow(array $formdata): string {
		$nr     = (string) ($formdata['original_rechnungsnummer'] ?? '');
		$betrag = $this->formatBetrag(abs((float) ($formdata['brutto'] ?? 0)));

		if (!empty($formdata['storno_teilweise'])) {
			return "Die übrigen Posten der Rechnung Nr. {$nr} bleiben bestehen. Haben Sie den stornierten Betrag von {$betrag} "
				. 'bereits bezahlt, erstatten wir ihn Ihnen.';
		}
		return "Die Rechnung Nr. {$nr} ist damit gegenstandslos. Haben Sie den Betrag von {$betrag} bereits bezahlt, "
			. 'erstatten wir ihn Ihnen. Andernfalls ist keine Zahlung mehr erforderlich.';
	}

	/**
	 * Dateiname der Stornorechnung aus der Stornonummer, z. B. "storno_2026-P-0148-S.pdf".
	 *
	 * @param string $prefix z. B. 'storno' oder 'storno_huette'.
	 *
	 * @return string
	 */
	protected function stornoDateiname(string $prefix = 'storno'): string {
		$nr = (string) preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) $this->getForm('stornonummer', ''));
		return $prefix . '_' . ($nr !== '' ? $nr : 'ohne_nummer') . '.pdf';
	}

	/**
	 * Betrag mit umgekehrtem Vorzeichen; Text bleibt Text, 0 bleibt 0 (kein "-0,00 €").
	 *
	 * @param float|string $wert
	 *
	 * @return float|string
	 */
	protected function negiere(float|string $wert): float|string {
		if (is_string($wert) && !is_numeric($wert)) {
			return $wert;
		}
		$zahl = (float) $wert;
		return abs($zahl) < 0.005 ? 0.0 : -$zahl;
	}

	/**
	 * Datum als Y-m-d oder d.m.Y in der Vereinszeitzone, sonst null.
	 *
	 * @param string $datum
	 *
	 * @return DateTimeImmutable|null
	 */
	protected function parseDatum(string $datum): ?DateTimeImmutable {
		$datum = trim($datum);
		if ($datum === '') {
			return null;
		}
		$tz = $this->now()->getTimezone();
		foreach (['!Y-m-d', '!d.m.Y'] as $format) {
			$wert = DateTimeImmutable::createFromFormat($format, substr($datum, 0, 10), $tz);
			if ($wert instanceof DateTimeImmutable) {
				return $wert;
			}
		}
		return null;
	}

	// -----------------------------------------------------------------------
	// Hilfsfunktionen
	// -----------------------------------------------------------------------

	/**
	 * Betrag im deutschen Format mit Währungszeichen, z. B. "12,50 €".
	 *
	 * @param float $betrag
	 *
	 * @return string
	 */
	protected function formatBetrag(float $betrag): string {
		return number_format($betrag, 2, ',', '') . ' €';
	}

	/**
	 * Eine Zeile für formdata['rechnungsposten'] erzeugen.
	 *
	 * Preise dürfen als Zahl oder bereits formatierter Text übergeben werden;
	 * PdfRechnungsdatenTrait formatiert Zahlen beim Rendern.
	 *
	 * @param string           $bezeichnung
	 * @param string           $anzahl      z. B. '1x', '3 Tage', ''.
	 * @param float|string     $einzelpreis
	 * @param float|string     $gesamtpreis
	 *
	 * @return array{bezeichnung: string, anzahl: string, einzelpreis: float|string, gesamtpreis: float|string}
	 */
	protected function posten(string $bezeichnung, string $anzahl, float|string $einzelpreis, float|string $gesamtpreis): array {
		return [
			'bezeichnung' => $bezeichnung,
			'anzahl'      => $anzahl,
			'einzelpreis' => $einzelpreis,
			'gesamtpreis' => $gesamtpreis,
		];
	}
}
