<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting\Reports;

use PHPUnit\Framework\TestCase;

final class GeneralLedgerReportTableTest extends TestCase
{
    public function test_general_ledger_uses_report_table_component(): void
    {
        $root = dirname(__DIR__, 4);
        $page = $root.'/resources/js/Pages/Accounting/Reports/GeneralLedger.vue';
        $component = $root.'/resources/js/Components/Reports/ReportTable.vue';

        self::assertFileExists($component, 'Komponen ReportTable wajib ada di katalog bersama.');
        self::assertFileExists($page);

        $source = (string) file_get_contents($page);

        self::assertStringNotContainsString('<table class="min-w-full text-sm">', $source, 'Buku besar tidak boleh memuat tabel mentah.');
        self::assertStringContainsString("import ReportTable from '../../../Components/Reports/ReportTable.vue';", $source, 'Buku besar wajib memakai ReportTable.');
        self::assertStringContainsString('<ReportTable', $source);
        self::assertStringContainsString('#before', $source, 'Baris pembuka wajib tetap tampil lewat slot before.');
        self::assertStringContainsString('#tfoot', $source, 'Total wajib tetap tampil lewat slot tfoot.');
        self::assertStringContainsString('opening.year.label', $source);
        self::assertStringContainsString('totals.cumulative', $source);
    }
}
