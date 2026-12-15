<?php

declare(strict_types=1);

namespace App\Documentos;

use App\Accounting\Application\AssetTransfers;
use App\Accounting\Application\AssetValuation;
use App\Inventario\Movimientos;

/**
 * What two sites need to agree on the price of the assets one hands over to the other (PDF, A4, one page each): what it cost,
 * how much it has depreciated, its book value (components included), who has had it and the price of its previous transfers. The
 * price is agreed over this sheet (the book value, the initial cost or any other amount) and recorded with the transfer.
 */
final readonly class TransferReport
{
    private const array TEXTS = [
        'es' => ['title' => 'Informe para el traslado de activos', 'as_of' => 'Valores al', 'serial' => 'Serie', 'site' => 'Sede dueña', 'acquired' => 'Compra', 'asset' => 'Activo',
            'cost' => 'Costo de compra', 'monthly' => 'Depreciación mensual', 'accumulated' => 'Depreciación acumulada', 'book' => 'Valor neto', 'total' => 'Total',
            'custodians' => 'Custodios', 'person' => 'Persona', 'area' => 'Área', 'from' => 'Desde', 'to' => 'Hasta', 'current' => 'Actual', 'none' => 'No ha tenido custodios.',
            'no_cost' => 'Sin costo registrado', 'price' => 'Precio acordado', 'other' => 'Otro monto', 'no_charge' => 'Sin cargo (donación)', 'gives' => 'Sede que entrega', 'receives' => 'Sede que recibe', 'file' => 'Informe_traslado',
            'previous' => 'Traslados anteriores', 'date' => 'Fecha', 'basis' => 'Base'],
        'en' => ['title' => 'Asset transfer report', 'as_of' => 'Values as of', 'serial' => 'Serial', 'site' => 'Owning site', 'acquired' => 'Purchased', 'asset' => 'Asset',
            'cost' => 'Purchase cost', 'monthly' => 'Monthly depreciation', 'accumulated' => 'Accumulated depreciation', 'book' => 'Net book value', 'total' => 'Total',
            'custodians' => 'Custodians', 'person' => 'Person', 'area' => 'Area', 'from' => 'From', 'to' => 'To', 'current' => 'Current', 'none' => 'It has had no custodians.',
            'no_cost' => 'No cost recorded', 'price' => 'Agreed price', 'other' => 'Other amount', 'no_charge' => 'No charge (gift)', 'gives' => 'Handing-over site', 'receives' => 'Receiving site', 'file' => 'Transfer_report',
            'previous' => 'Previous transfers', 'date' => 'Date', 'basis' => 'Basis'],
        'it' => ['title' => 'Rapporto per il trasferimento di beni', 'as_of' => 'Valori al', 'serial' => 'Seriale', 'site' => 'Sede proprietaria', 'acquired' => 'Acquisto', 'asset' => 'Bene',
            'cost' => "Costo d'acquisto", 'monthly' => 'Ammortamento mensile', 'accumulated' => 'Ammortamento accumulato', 'book' => 'Valore netto', 'total' => 'Totale',
            'custodians' => 'Custodi', 'person' => 'Persona', 'area' => 'Area', 'from' => 'Dal', 'to' => 'Al', 'current' => 'Attuale', 'none' => 'Non ha avuto custodi.',
            'no_cost' => 'Nessun costo registrato', 'price' => 'Prezzo concordato', 'other' => 'Altro importo', 'no_charge' => 'Senza addebito (donazione)', 'gives' => 'Sede che consegna', 'receives' => 'Sede che riceve', 'file' => 'Rapporto_trasferimento',
            'previous' => 'Trasferimenti precedenti', 'date' => 'Data', 'basis' => 'Base'],
    ];
    private const string STYLES = '
        h1{text-align:center;font-size:16pt;margin:0 0 3pt} h2{font-size:12pt;margin:0 0 3pt} h3{font-size:9.5pt;margin:10pt 0 3pt}
        .date{text-align:center;font-size:9pt;margin-bottom:10pt} .small{font-size:9pt;margin-bottom:6pt}
        .asset{page-break-after:always} .asset:last-child{page-break-after:auto}
        table{border-collapse:collapse;width:100%;font-size:8.5pt} th{background:#E8EEF3;text-align:left} th,td{border:0.3pt solid #B8C4CC;padding:3pt;vertical-align:top}
        .n{text-align:right} .price{font-size:9.5pt;margin-top:5pt} .signs td{border:0;padding-top:1.6cm;text-align:center;width:50%}';

    public function __construct(private AssetValuation $valuation, private AssetTransfers $transfers, private Movimientos $movements, private FormatoLocal $format)
    {
    }

    /**
     * @param non-empty-list<string> $assets hex
     *
     * @return array{0: string, 1: string} content and file name
     */
    public function build(array $assets, \DateTimeImmutable $asOf, Idioma $language): array
    {
        $t = $language->de(self::TEXTS);
        $e = Pdf::e(...);
        $html = '';
        foreach ($assets as $asset) {
            $value = $this->valuation->forAsset($asset, $asOf);
            $root = $value['asset'];
            $html .= '<div class="asset"><h1>'.$e($t['title']).'</h1><div class="date">'.$e("{$t['as_of']} {$asOf->format('Y-m-d')}").'</div>'
                .'<h2>'.$e(implode(' · ', array_filter([$root['code'], $root['type'], $root['product']]))).'</h2>'
                .'<div class="small">'.$e("{$t['serial']}: {$root['serial']}   ·   {$t['site']}: ".($root['site'] ?? '—')."   ·   {$t['acquired']}: {$root['acquired_on']}").'</div>'
                .$this->values($root, $value['totals'], $t, $language).$this->custodians($asset, $t).$this->previous($asset, $t, $language).'<h3>'.$e($t['price']).'</h3>';
            foreach ([$t['book'], $t['cost'], $t['other']] as $option) {
                $html .= '<div class="price">[&nbsp;&nbsp;&nbsp;]&nbsp; '.$e($option).': ____________________</div>';
            }
            $html .= '<table class="signs"><tr><td>______________________________<br>'.$e($t['gives']).'</td><td>______________________________<br>'.$e($t['receives']).'</td></tr></table></div>';
        }

        return [Pdf::desdeHtml($html, self::STYLES, 'a4', 'portrait', '1.5cm', $t['title'], '', $language), "{$t['file']}_{$asOf->format('Ymd')}.pdf"];
    }

    /**
     * @param array<string, mixed>       $root   the asset with its components nested
     * @param list<array<string, mixed>> $totals one per currency
     * @param array<string, string>      $t
     */
    private function values(array $root, array $totals, array $t, Idioma $language): string
    {
        $e = Pdf::e(...);
        $rows = '';
        $pending = [$root];
        while ([] !== $pending) {
            $line = array_shift($pending);
            $pending = [...$line['components'], ...$pending];
            $name = $e(implode(' · ', array_filter([$line['code'], $line['product'] ?? $line['type']])));
            $rows .= "<tr><td>{$name}</td>".(null === $line['acquisition_cost'] ? '<td colspan="4">'.$e($t['no_cost']).'</td>'
                : self::amounts([$line['acquisition_cost'], $line['monthly_depreciation'], $line['accumulated_depreciation'], $line['book_value']], (string) $line['currency'], 'td', $language)).'</tr>';
        }
        foreach ($totals as $total) {
            $rows .= '<tr><th>'.$e($t['total']).'</th>'.self::amounts([$total['acquisition_cost'], null, $total['accumulated_depreciation'], $total['book_value']], (string) $total['currency'], 'th', $language).'</tr>';
        }

        return self::table([$t['asset'], $t['cost'], $t['monthly'], $t['accumulated'], $t['book']], $rows);
    }

    /** @param array<string, string> $t */
    private function custodians(string $asset, array $t): string
    {
        $rows = '';
        foreach ($this->movements->historial($asset) as $m) {
            $cells = [null === $m['persona'] ? '—' : "{$m['persona']['PER_Primer_Nombre']} {$m['persona']['PER_Primer_Apellido']}", $m['area']['ARE_Nombre'] ?? '—',
                $this->format->fechaDeMomento($m['MOV_Fecha_Asignacion']), null === $m['MOV_Fecha_Devolucion'] ? $t['current'] : $this->format->fechaDeMomento($m['MOV_Fecha_Devolucion'])];
            $rows .= '<tr>'.implode('', array_map(static fn (string $v): string => '<td>'.Pdf::e($v).'</td>', $cells)).'</tr>';
        }

        return '<h3>'.Pdf::e($t['custodians']).'</h3>'.('' === $rows ? '<div class="small">'.Pdf::e($t['none']).'</div>' : self::table([$t['person'], $t['area'], $t['from'], $t['to']], $rows));
    }

    /** @param array<string, string> $t */
    private function previous(string $asset, array $t, Idioma $language): string
    {
        $bases = [AssetTransfers::BOOK_VALUE => $t['book'], AssetTransfers::COST => $t['cost'], AssetTransfers::OTHER => $t['other'], AssetTransfers::NO_CHARGE => $t['no_charge']];
        $rows = '';
        foreach ($this->transfers->history($asset) as $x) {
            $rows .= '<tr>'.implode('', array_map(static fn (string $v): string => '<td>'.Pdf::e($v).'</td>', [(string) $x['agreed_on'], (string) $x['from_site'],
                (string) $x['to_site'], $bases[$x['basis']]])).self::amounts([$x['price']], (string) $x['currency'], 'td', $language).'</tr>';
        }

        return '' === $rows ? '' : '<h3>'.Pdf::e($t['previous']).'</h3>'.self::table([$t['date'], $t['gives'], $t['receives'], $t['basis'], $t['price']], $rows);
    }

    /** @param list<string> $headings */
    private static function table(array $headings, string $rows): string
    {
        return '<table><tr>'.implode('', array_map(static fn (string $h): string => '<th>'.Pdf::e($h).'</th>', $headings)).'</tr>'.$rows.'</table>';
    }

    /** @param list<?string> $amounts */
    private static function amounts(array $amounts, string $currency, string $tag, Idioma $language): string
    {
        return implode('', array_map(static fn (?string $a): string => "<{$tag} class=\"n\">".(null === $a ? '' : Pdf::e(FormatoLocal::montoLegible($a, $currency, $language)))."</{$tag}>", $amounts));
    }
}
