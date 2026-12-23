<?php

namespace App\Services;

use App\Models\Calculation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class CsvExportService
{
    /**
     * Exporta el reporte completo de liquidación en CSV sin comas de miles en campos numéricos.
     */
    public function exportCalculationToCsv(Calculation $calculation): string
    {
        $calculation->load('items.tariffCode');

        $headers = [
            'Número de Parte',
            'Descripción (EN)',
            'Descripción (ES)',
            'Código Arancelario',
            'Código Liberatorio (TPNG)',
            'ICE Exento',
            'Razón Exoneración ICE',
            'IVA Exento',
            'Razón Exoneración IVA',
            'Peso Unitario',
            'Cantidad',
            'Precio Unit. FOB',
            'Valor Total FOB',
            'Flete Prorrateado',
            'Seguro Prorrateado',
            'Otros Costos Pre-Impuestos',
            'Valor CIF',
            'Tasa Arancelaria (%)',
            'Tasa Específica (USD)',
            'Unidad Específica',
            'Arancel Específico',
            'Arancel Total',
            'Tasa FODINFA (%)',
            'FODINFA',
            'Tasa ICE (%)',
            'ICE',
            'Tasa IVA (%)',
            'IVA',
            'Total Impuestos',
            'Otros Costos Post-Impuestos',
            'Costo Total',
            'Costo Unitario',
            'Precio de Venta',
            'Precio Unit. Venta',
            'Margen Ganancia Individual (%)',
        ];

        $filename = storage_path('app/exports/calculation_'.$calculation->id.'_'.date('Y-m-d_H-i-s').'.csv');

        if (! is_dir(dirname($filename))) {
            mkdir(dirname($filename), 0755, true);
        }

        $file = fopen($filename, 'w');
        fputcsv($file, $headers);

        foreach ($calculation->items as $item) {
            $row = [
                $item->part_number ?: '',
                $item->description_en,
                $item->description_es ?: '',
                $item->hs_code ?: '',
                $item->liberation_code ?: '',
                $item->ice_exempt ? 'Sí' : 'No',
                $item->ice_exempt_reason ?: '',
                $item->iva_exempt ? 'Sí' : 'No',
                $item->iva_exempt_reason ?: '',
                $item->unit_weight !== null ? number_format((float) $item->unit_weight, 4, '.', '') : '',
                number_format((float) $item->quantity, 4, '.', ''),
                number_format((float) $item->unit_price_fob, 4, '.', ''),
                number_format((float) $item->total_fob_value, 2, '.', ''),
                number_format((float) $item->prorated_freight, 4, '.', ''),
                number_format((float) $item->prorated_insurance, 4, '.', ''),
                number_format((float) $item->prorated_additional_pre_tax, 4, '.', ''),
                number_format((float) $item->cif_value, 2, '.', ''),
                number_format((float) $item->tariff_rate, 4, '.', ''),
                number_format((float) ($item->specific_tariff_rate ?? 0), 4, '.', ''),
                $item->specific_tariff_unit ?: '',
                number_format((float) ($item->specific_tariff_amount ?? 0), 4, '.', ''),
                number_format((float) $item->tariff_amount, 4, '.', ''),
                number_format((float) $item->fodinfa_rate, 4, '.', ''),
                number_format((float) $item->fodinfa_amount, 4, '.', ''),
                number_format((float) $item->ice_rate, 4, '.', ''),
                number_format((float) $item->ice_amount, 4, '.', ''),
                number_format((float) $item->iva_rate, 4, '.', ''),
                number_format((float) $item->iva_amount, 4, '.', ''),
                number_format((float) $item->total_taxes, 4, '.', ''),
                number_format((float) $item->prorated_additional_post_tax, 4, '.', ''),
                number_format((float) $item->total_cost, 2, '.', ''),
                number_format((float) $item->unit_cost, 4, '.', ''),
                number_format((float) $item->sale_price, 2, '.', ''),
                number_format((float) $item->unit_sale_price, 4, '.', ''),
                $item->profit_margin_percent !== null ? number_format((float) $item->profit_margin_percent, 4, '.', '') : '',
            ];

            fputcsv($file, $row);
        }

        fclose($file);

        return $filename;
    }

    /**
     * Exporta el CSV estándar de 12 columnas 100% compatible para reimportación directa en TaxImportEC.
     */
    public function exportCalculationInputTemplateCsv(Calculation $calculation): string
    {
        $calculation->load('items');

        $headers = [
            'part_number',
            'description_en',
            'description_es',
            'hs_code',
            'liberation_code',
            'ice_exempt',
            'ice_exempt_reason',
            'iva_exempt',
            'iva_exempt_reason',
            'unit_weight',
            'quantity',
            'unit_price_fob',
        ];

        $filename = storage_path('app/exports/calculation_input_'.$calculation->id.'_'.date('Y-m-d_H-i-s').'.csv');

        if (! is_dir(dirname($filename))) {
            mkdir(dirname($filename), 0755, true);
        }

        $file = fopen($filename, 'w');
        fputcsv($file, $headers);

        foreach ($calculation->items as $item) {
            $qty = (float) $item->quantity;
            $qtyFormatted = floor($qty) == $qty
                ? (string) ((int) $qty)
                : rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.');

            $row = [
                $item->part_number ?: '',
                $item->description_en,
                $item->description_es ?: '',
                $item->hs_code ?: '',
                $item->liberation_code ?: '',
                $item->ice_exempt ? 'true' : 'false',
                $item->ice_exempt ? ($item->ice_exempt_reason ?: 'N/A') : 'N/A',
                $item->iva_exempt ? 'true' : 'false',
                $item->iva_exempt ? ($item->iva_exempt_reason ?: 'N/A') : 'N/A',
                $item->unit_weight !== null ? rtrim(rtrim(number_format((float) $item->unit_weight, 4, '.', ''), '0'), '.') : '',
                $qtyFormatted,
                number_format((float) $item->unit_price_fob, 2, '.', ''),
            ];

            fputcsv($file, $row);
        }

        fclose($file);

        return $filename;
    }

    public function exportCalculationToExcel(Calculation $calculation): string
    {
        $calculation->load('items.tariffCode');

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Cálculo de Impuestos');

        $headers = [
            'A1' => 'Número de Parte',
            'B1' => 'Descripción (EN)',
            'C1' => 'Descripción (ES)',
            'D1' => 'Código Arancelario',
            'E1' => 'Código Liberatorio (TPNG)',
            'F1' => 'ICE Exento',
            'G1' => 'Razón Exoneración ICE',
            'H1' => 'IVA Exento',
            'I1' => 'Razón Exoneración IVA',
            'J1' => 'Peso Unitario',
            'K1' => 'Cantidad',
            'L1' => 'Precio Unit. FOB',
            'M1' => 'Valor Total FOB',
            'N1' => 'Flete Prorrateado',
            'O1' => 'Seguro Prorrateado',
            'P1' => 'Otros Costos Pre-Impuestos',
            'Q1' => 'Valor CIF',
            'R1' => 'Tasa Arancelaria (%)',
            'S1' => 'Tasa Específica (USD)',
            'T1' => 'Unidad Específica',
            'U1' => 'Arancel Específico',
            'V1' => 'Arancel Total',
            'W1' => 'Tasa FODINFA (%)',
            'X1' => 'FODINFA',
            'Y1' => 'Tasa ICE (%)',
            'Z1' => 'ICE',
            'AA1' => 'Tasa IVA (%)',
            'AB1' => 'IVA',
            'AC1' => 'Total Impuestos',
            'AD1' => 'Otros Costos Post-Impuestos',
            'AE1' => 'Costo Total',
            'AF1' => 'Costo Unitario',
            'AG1' => 'Precio de Venta',
            'AH1' => 'Precio Unit. Venta',
            'AI1' => 'Margen Ganancia Individual (%)',
        ];

        foreach ($headers as $cell => $header) {
            $sheet->setCellValue($cell, $header);
        }

        $headerStyle = [
            'font' => ['bold' => true],
            'fill' => [
                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'E0E0E0'],
            ],
        ];
        $sheet->getStyle('A1:AI1')->applyFromArray($headerStyle);

        $row = 2;
        foreach ($calculation->items as $item) {
            $sheet->setCellValue("A{$row}", $item->part_number ?: '');
            $sheet->setCellValue("B{$row}", $item->description_en);
            $sheet->setCellValue("C{$row}", $item->description_es ?: '');
            $sheet->setCellValueExplicit("D{$row}", (string) ($item->hs_code ?: ''), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("E{$row}", (string) ($item->liberation_code ?: ''), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->setCellValue("F{$row}", $item->ice_exempt ? 'Sí' : 'No');
            $sheet->setCellValue("G{$row}", $item->ice_exempt_reason ?: '');
            $sheet->setCellValue("H{$row}", $item->iva_exempt ? 'Sí' : 'No');
            $sheet->setCellValue("I{$row}", $item->iva_exempt_reason ?: '');
            $sheet->setCellValue("J{$row}", $item->unit_weight !== null ? (float) $item->unit_weight : '');
            $sheet->setCellValue("K{$row}", (float) $item->quantity);
            $sheet->setCellValue("L{$row}", (float) $item->unit_price_fob);
            $sheet->setCellValue("M{$row}", (float) $item->total_fob_value);
            $sheet->setCellValue("N{$row}", (float) $item->prorated_freight);
            $sheet->setCellValue("O{$row}", (float) $item->prorated_insurance);
            $sheet->setCellValue("P{$row}", (float) $item->prorated_additional_pre_tax);
            $sheet->setCellValue("Q{$row}", (float) $item->cif_value);
            $sheet->setCellValue("R{$row}", (float) $item->tariff_rate);
            $sheet->setCellValue("S{$row}", (float) ($item->specific_tariff_rate ?? 0));
            $sheet->setCellValue("T{$row}", $item->specific_tariff_unit ?: '');
            $sheet->setCellValue("U{$row}", (float) ($item->specific_tariff_amount ?? 0));
            $sheet->setCellValue("V{$row}", (float) $item->tariff_amount);
            $sheet->setCellValue("W{$row}", (float) $item->fodinfa_rate);
            $sheet->setCellValue("X{$row}", (float) $item->fodinfa_amount);
            $sheet->setCellValue("Y{$row}", (float) $item->ice_rate);
            $sheet->setCellValue("Z{$row}", (float) $item->ice_amount);
            $sheet->setCellValue("AA{$row}", (float) $item->iva_rate);
            $sheet->setCellValue("AB{$row}", (float) $item->iva_amount);
            $sheet->setCellValue("AC{$row}", (float) $item->total_taxes);
            $sheet->setCellValue("AD{$row}", (float) $item->prorated_additional_post_tax);
            $sheet->setCellValue("AE{$row}", (float) $item->total_cost);
            $sheet->setCellValue("AF{$row}", (float) $item->unit_cost);
            $sheet->setCellValue("AG{$row}", (float) $item->sale_price);
            $sheet->setCellValue("AH{$row}", (float) $item->unit_sale_price);
            $sheet->setCellValue("AI{$row}", $item->profit_margin_percent !== null ? (float) $item->profit_margin_percent : '');

            $row++;
        }

        $columns = array_merge(range('A', 'Z'), ['AA', 'AB', 'AC', 'AD', 'AE', 'AF', 'AG', 'AH', 'AI']);
        foreach ($columns as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        $filename = storage_path('app/exports/calculation_'.$calculation->id.'_'.date('Y-m-d_H-i-s').'.xlsx');

        if (! is_dir(dirname($filename))) {
            mkdir(dirname($filename), 0755, true);
        }

        $writer = new Xlsx($spreadsheet);
        $writer->save($filename);

        return $filename;
    }
}
