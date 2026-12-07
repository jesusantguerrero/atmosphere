<?php

namespace Tests\Unit;

use App\Domains\Automation\Models\Automation;
use App\Domains\Integration\Actions\APAP\APAPAlert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ApapAlertTest extends TestCase
{
    /**
     * @param  array<int, string>  $cells
     * @return array{id: string, message: string, date: string}
     */
    private function mail(string $productLine, array $cells, string $receivedAt): array
    {
        $rows = collect($cells)->map(fn (string $cell) => "<td>{$cell}</td>")->chunk(2)->map(fn ($pair) => '<tr>'.$pair->implode('').'</tr>')->implode('');

        return [
            'id' => '19aeb3c2d4f5a6b7',
            'message' => "<html><body><table><tr><td><p>Hola JESUS GUERRERO,</p><p>{$productLine}</p></td></tr></table><table class=\"table_trans_body\">{$rows}</table></body></html>",
            'date' => $receivedAt,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function purchase(bool $withDate = true): array
    {
        return [
            'Detalle de la transacción', '', '', '', '',
            $withDate ? 'Fecha:' : 'Referencia:', $withDate ? '04/12/2026' : '0042',
            'Hora:', '20:19',
            'Moneda:', 'RD pesos dominicanos',
            'Monto:', '934.91',
            'Comercio:', 'LA SIRENA LA ROMANA MC',
            'Estado:', 'APROBADA',
        ];
    }

    #[Test]
    public function a_purchase_at_night_keeps_the_date_the_email_states(): void
    {
        $transaction = (new APAPAlert)->handle(new Automation, $this->mail(
            'Tu tarjeta de Crédito titular-Visa Gold Sirena APAP terminada en 3092 presenta una transacción, con el siguiente detalle:',
            $this->purchase(),
            'Sat, 05 Dec 2026 00:19:40 +0000'
        ));

        $this->assertSame('2026-12-04', $transaction->date);
        $this->assertEquals('934.91', $transaction->amount);
        $this->assertSame('LA SIRENA LA ROMANA MC', $transaction->payee);
        $this->assertSame('3092', $transaction->productCode);
    }

    #[Test]
    public function without_a_stated_date_it_takes_the_day_the_email_arrived_in_santo_domingo(): void
    {
        $transaction = (new APAPAlert)->handle(new Automation, $this->mail(
            'Tu tarjeta de Crédito titular-Visa Gold Sirena APAP terminada en 3092 presenta una transacción, con el siguiente detalle:',
            $this->purchase(withDate: false),
            'Sat, 05 Dec 2026 00:19:40 +0000'
        ));

        $this->assertSame('2026-12-04', $transaction->date);
    }

    #[Test]
    public function a_payment_reminder_is_not_a_purchase(): void
    {
        $transaction = (new APAPAlert)->handle(new Automation, $this->mail(
            'Tu Tarjeta de Crédito APAP VISA GOLD SIRENA, terminada en 3092 presenta pago próximo a vencer.',
            [
                'Resumen', '', '', '', '', '', '',
                'Fecha límite de pago:', '14 /12 /2026',
                'Balance al Corte RD$:', '42,248.92',
                'Balance al Corte US$:', '0.00',
                'Pago mínimo RD$:', '1,174.00',
                'Pago mínimo US$:', '0.00',
            ],
            'Fri, 04 Dec 2026 13:02:11 +0000'
        ));

        $this->assertNull($transaction);
    }
}
