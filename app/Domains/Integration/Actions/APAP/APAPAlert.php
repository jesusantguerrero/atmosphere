<?php

namespace App\Domains\Integration\Actions\APAP;

use App\Domains\Automation\Models\Automation;
use App\Domains\Integration\Concerns\MailToTransaction;
use App\Domains\Integration\Concerns\TransactionDataDTO;
use App\Models\Setting;
use Exception;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Symfony\Component\DomCrawler\Crawler;

class APAPAlert implements MailToTransaction
{
    use APAPAction;

    public function handle(Automation $automation, mixed $mail, int $index = 0): ?TransactionDataDTO
    {
        $html = str_replace('<?xml version="1.0" encoding="utf-8"?>', '', $mail['message']);
        $html = str_replace('<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">', '', $html);
        // dd($html);
        $body = new Crawler($html, true, null, true);
        // try {
        if (! $body) {
            return null;
        }
        $productLine = $body->filter('table p:nth-child(2)')->first()->text();
        // the product line is like this: "Tu tarjeta de Crédito titular-Visa Gold APAP terminada en 7106 presenta\n                                        una transacción, con el siguiente detalle:"
        // we need to extract the product name between "titular-" and "terminada"
        // and the number after "terminada en"

        // Clean up encoding issues, non-breaking spaces, and newlines
        $productLine = str_replace("\xc2\xa0", ' ', $productLine); // Replace non-breaking space
        $productLine = preg_replace('/[\s\n\r]+/', ' ', $productLine); // Replace multiple whitespace/newlines with single space
        $productLine = trim($productLine);

        // Use regex to extract product name between "titular-" and "terminada"
        preg_match('/titular-(.*?)\s+terminada/', $productLine, $matches);
        $product = isset($matches[1]) ? trim($matches[1]) : '';
        if ($product === '' && preg_match('/^Tu\s+(.*?)\s+terminada/iu', $productLine, $accountMatches)) {
            $product = trim($accountMatches[1]);
        }

        // Extract product code after "terminada en"
        preg_match('/terminada en\s+\D*?(\d+)/', $productLine, $codeMatches);
        $productCode = isset($codeMatches[1]) ? substr($codeMatches[1], -4) : '';

        $tdValues = $body->filter('table td')->each(function (Crawler $node) {
            return $node->text();
        });

        $details = self::details($tdValues);
        if (! isset($details['monto'], $details['comercio'])) {
            return null;
        }

        $total = (float) str_replace(',', '', $tdValues[13]);
        $type = 1;

        return new TransactionDataDTO([
            'id' => (string) $mail['id'],
            'date' => self::date($automation, $mail, $details['fecha'] ?? null),
            'payee' => $tdValues[15],
            'category' => '',
            'categoryGroup' => '',
            'description' => $product !== '' ? $product : $tdValues[15],
            'productCode' => $productCode,
            'productName' => $product,
            'amount' => $total * $type,
            'currencyCode' => APAP::parseCurrency($tdValues[11]) ?? 'DOP',
            'productBrand' => 'APAP',
            'direction' => APAP::parseDirection($tdValues[15]),
        ]);
        // } catch (Exception $e) {
        //     Log::error($e->getMessage(), [$e]);
        //     return null;
        // }

    }

    /**
     * The «Detalle de la transacción» rows by label: «Fecha:» → fecha. A payment reminder has
     * «Fecha límite de pago» and «Pago mínimo» instead, so it has no monto nor comercio.
     *
     * @param  array<int, string>  $tdValues
     * @return array<string, string>
     */
    private static function details(array $tdValues): array
    {
        $details = [];
        foreach ($tdValues as $index => $text) {
            $label = mb_strtolower(trim(trim(self::clean($text), ':')));
            if (in_array($label, ['fecha', 'hora', 'moneda', 'monto', 'comercio'], true) && isset($tdValues[$index + 1])) {
                $details[$label] ??= self::clean($tdValues[$index + 1]);
            }
        }

        return $details;
    }

    private static function clean(string $text): string
    {
        return trim(str_replace("\u{00A0}", ' ', $text));
    }

    /**
     * The purchase date the email states (dd/mm/yyyy). Without it, the day the email arrived in the
     * household time zone: a purchase at 8pm arrives after midnight UTC.
     *
     * @param  array<string, mixed>  $mail
     */
    private static function date(Automation $automation, array $mail, ?string $stated): string
    {
        if ($stated && preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/', $stated)) {
            return Carbon::createFromFormat('d/m/Y', $stated)->format('Y-m-d');
        }

        $timezone = ($automation->team_id ? Setting::getByTeam($automation->team_id)['team_timezone'] ?? null : null) ?? 'America/Santo_Domingo';

        return Carbon::parse($mail['date'])->setTimezone($timezone)->format('Y-m-d');
    }
}
