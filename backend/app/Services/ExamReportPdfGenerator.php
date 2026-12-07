<?php

namespace App\Services;

class ExamReportPdfGenerator
{
    private array $pages = [];
    private int $currentPage = -1;
    private float $pageWidth = 595.28;
    private float $pageHeight = 841.89;
    private float $currentY = 790;
    private float $leftMargin = 40;
    private float $rightMargin = 40;

    public function __construct()
    {
        $this->addPage();
    }

    public function addPage(): void
    {
        $this->currentPage++;
        $this->pages[$this->currentPage] = '';
        $this->currentY = 790;
    }

    private function appendStream(string $str): void
    {
        $this->pages[$this->currentPage] .= $str . "\n";
    }

    public function setFillColor(float $r, float $g, float $b): void
    {
        $this->appendStream(sprintf('%.3F %.3F %.3F rg', $r, $g, $b));
    }

    public function setStrokeColor(float $r, float $g, float $b): void
    {
        $this->appendStream(sprintf('%.3F %.3F %.3F RG', $r, $g, $b));
    }

    public function drawRect(float $x, float $y, float $w, float $h, bool $fill = true, bool $stroke = false): void
    {
        // In PDF, rect y is bottom of rect
        $op = ($fill && $stroke) ? 'B' : ($fill ? 'f' : 'S');
        $this->appendStream(sprintf('%.2F %.2F %.2F %.2F re %s', $x, $y, $w, $h, $op));
    }

    public function drawLine(float $x1, float $y1, float $x2, float $y2, float $lineWidth = 1): void
    {
        $this->appendStream(sprintf('%.2F w %.2F %.2F m %.2F %.2F l S', $lineWidth, $x1, $y1, $x2, $y2));
    }

    private function escapePdfString(string $text): string
    {
        // Convert UTF-8 to Windows-1252/ISO-8859-1 for standard Type1 PDF fonts
        $encoded = @iconv('UTF-8', 'windows-1252//TRANSLIT', $text);
        if ($encoded === false) {
            $encoded = utf8_decode($text);
        }
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $encoded);
        return $escaped;
    }

    public function drawText(float $x, float $y, string $text, string $font = 'F1', float $size = 10): void
    {
        $clean = $this->escapePdfString($text);
        $this->appendStream(sprintf('BT /%s %.2F Tf %.2F %.2F Td (%s) Tj ET', $font, $size, $x, $y, $clean));
    }

    public function getY(): float
    {
        return $this->currentY;
    }

    public function checkPageBreak(float $neededSpace): void
    {
        if ($this->currentY - $neededSpace < 50) {
            $this->addPage();
        }
    }

    public function generateReportPdf(array $data): string
    {
        $exam = $data['exam'] ?? [];
        $summary = $data['summary'] ?? [];
        $events = $data['events'] ?? [];
        $roster = $data['roster'] ?? [];
        $generatedBy = $data['generatedBy'] ?? 'Sistema';
        $generatedAt = $data['generatedAt'] ?? date('Y-m-d H:i:s');
        $reportId = $data['reportId'] ?? 1;

        $usableWidth = $this->pageWidth - $this->leftMargin - $this->rightMargin;

        // Header Background
        $this->setFillColor(0.96, 0.96, 0.97);
        $this->drawRect($this->leftMargin, $this->currentY - 60, $usableWidth, 68, true, false);

        // Header border bottom
        $this->setStrokeColor(0.1, 0.1, 0.1);
        $this->drawLine($this->leftMargin, $this->currentY - 60, $this->leftMargin + $usableWidth, $this->currentY - 60, 2);

        // Header Text
        $this->setFillColor(0, 0, 0);
        $this->drawText($this->leftMargin + 12, $this->currentY - 14, 'SISTEMA DE CONTROL DE ACCESO A EXÁMENES', 'F2', 12);
        $this->drawText($this->leftMargin + 12, $this->currentY - 32, 'ACTA OFICIAL Y REPORTE DE INCIDENCIAS DEL EXAMEN', 'F2', 11);
        $this->setFillColor(0.4, 0.4, 0.4);
        $this->drawText($this->leftMargin + 12, $this->currentY - 48, "Reporte Oficial #{$reportId} · Generado: {$generatedAt} por {$generatedBy}", 'F1', 8.5);

        $this->currentY -= 80;

        // Exam Info Card
        $this->setFillColor(0.98, 0.98, 0.99);
        $this->setStrokeColor(0.85, 0.85, 0.87);
        $this->drawRect($this->leftMargin, $this->currentY - 70, $usableWidth, 70, true, true);

        $subjectName = strtoupper((string) ($exam['subject_name'] ?? 'EXAMEN'));
        $groupName = (string) ($exam['group'] ?? '-');
        $examType = strtoupper((string) ($exam['exam_type'] ?? 'PARCIAL'));
        $teacher = (string) ($exam['teacher_name'] ?? 'Docente no asignado');
        $date = (string) ($exam['date'] ?? '-');
        $hours = trim(($exam['start_time'] ?? '-') . ' a ' . ($exam['end_time'] ?? '-'));
        $rooms = !empty($exam['rooms']) ? implode(', ', array_column($exam['rooms'], 'room_name')) : 'Sin aula';

        $this->setFillColor(0.08, 0.08, 0.1);
        $this->drawText($this->leftMargin + 10, $this->currentY - 18, "{$subjectName} (Grupo {$groupName}) — {$examType}", 'F2', 10.5);

        $this->setFillColor(0.3, 0.3, 0.3);
        $this->drawText($this->leftMargin + 10, $this->currentY - 36, "Docente Titular: {$teacher}", 'F1', 9);
        $this->drawText($this->leftMargin + 10, $this->currentY - 50, "Fecha: {$date}   |   Horario: {$hours}", 'F1', 9);
        $this->drawText($this->leftMargin + 10, $this->currentY - 64, "Puntos de Control / Aulas: {$rooms}", 'F1', 9);

        $this->currentY -= 88;

        // Resumen Cuantitativo KPI
        $this->setFillColor(0.08, 0.08, 0.1);
        $this->drawText($this->leftMargin, $this->currentY, 'RESUMEN CUANTITATIVO DEL EXAMEN', 'F2', 10);
        $this->currentY -= 12;

        $kpiW = ($usableWidth - 18) / 4;
        $kpis = [
            ['label' => 'INGRESOS', 'val' => ($summary['total_entered'] ?? 0) . '/' . ($summary['total_assigned'] ?? 0), 'r' => 0.08, 'g' => 0.5, 'b' => 0.23],
            ['label' => 'OBSERVACIONES', 'val' => (string) ($summary['total_observations'] ?? 0), 'r' => 0.7, 'g' => 0.33, 'b' => 0.04],
            ['label' => 'EXPULSIONES', 'val' => (string) ($summary['total_expulsions'] ?? 0), 'r' => 0.65, 'g' => 0.23, 'b' => 0.2],
            ['label' => 'INCIDENTES AULA', 'val' => (string) ($summary['total_incidents'] ?? 0), 'r' => 0.15, 'g' => 0.45, 'b' => 0.9],
        ];

        for ($i = 0; $i < 4; $i++) {
            $kx = $this->leftMargin + ($i * ($kpiW + 6));
            $kpi = $kpis[$i];

            $this->setFillColor(0.96, 0.96, 0.97);
            $this->setStrokeColor(0.85, 0.85, 0.87);
            $this->drawRect($kx, $this->currentY - 32, $kpiW, 32, true, true);

            // Colored indicator bar
            $this->setFillColor($kpi['r'], $kpi['g'], $kpi['b']);
            $this->drawRect($kx, $this->currentY - 32, 4, 32, true, false);

            $this->setFillColor($kpi['r'], $kpi['g'], $kpi['b']);
            $this->drawText($kx + 10, $this->currentY - 16, $kpi['val'], 'F2', 11);
            $this->setFillColor(0.35, 0.35, 0.35);
            $this->drawText($kx + 10, $this->currentY - 27, $kpi['label'], 'F1', 7);
        }

        $this->currentY -= 50;

        // SECCIÓN: REGISTROS Y EVENTOS DEL EXAMEN
        $this->setFillColor(0.08, 0.08, 0.1);
        $this->drawText($this->leftMargin, $this->currentY, 'CRONOLOGÍA DE EVENTOS E INCIDENCIAS', 'F2', 10);
        $this->currentY -= 14;

        // Table Header
        $this->setFillColor(0.2, 0.2, 0.25);
        $this->drawRect($this->leftMargin, $this->currentY - 14, $usableWidth, 16, true, false);
        $this->setFillColor(1, 1, 1);
        $this->drawText($this->leftMargin + 6, $this->currentY - 11, 'HORA', 'F2', 8);
        $this->drawText($this->leftMargin + 48, $this->currentY - 11, 'TIPO / CATEGORÍA', 'F2', 8);
        $this->drawText($this->leftMargin + 130, $this->currentY - 11, 'ESTUDIANTE / RESPONSABLE', 'F2', 8);
        $this->drawText($this->leftMargin + 310, $this->currentY - 11, 'DETALLE / OBSERVACIÓN', 'F2', 8);

        $this->currentY -= 18;

        if (empty($events)) {
            $this->setFillColor(0.4, 0.4, 0.4);
            $this->drawText($this->leftMargin + 10, $this->currentY - 12, 'No se registraron incidencias ni eventos durante este examen.', 'F1', 9);
            $this->currentY -= 20;
        } else {
            $rowAlt = false;
            foreach ($events as $ev) {
                $this->checkPageBreak(30);

                $rowAlt = !$rowAlt;
                if ($rowAlt) {
                    $this->setFillColor(0.97, 0.97, 0.98);
                    $this->drawRect($this->leftMargin, $this->currentY - 16, $usableWidth, 18, true, false);
                }

                $time = substr((string) ($ev['time'] ?? $ev['timestamp'] ?? '-'), 0, 8);
                $type = strtoupper((string) ($ev['type'] ?? 'EVENTO'));
                $title = (string) ($ev['title'] ?? '-');
                $detail = (string) ($ev['detail'] ?? '-');
                if (mb_strlen($detail) > 55) {
                    $detail = mb_substr($detail, 0, 52) . '...';
                }
                if (mb_strlen($title) > 35) {
                    $title = mb_substr($title, 0, 32) . '...';
                }

                $this->setFillColor(0.3, 0.3, 0.3);
                $this->drawText($this->leftMargin + 6, $this->currentY - 12, $time, 'F1', 8);

                // Type badge color
                if ($type === 'EXPULSION') {
                    $this->setFillColor(0.65, 0.23, 0.2);
                } elseif ($type === 'INCIDENTE') {
                    $this->setFillColor(0.15, 0.45, 0.9);
                } elseif ($type === 'AUTORIZACION' || $type === 'OBSERVACION') {
                    $this->setFillColor(0.7, 0.33, 0.04);
                } else {
                    $this->setFillColor(0.08, 0.5, 0.23);
                }
                $this->drawText($this->leftMargin + 48, $this->currentY - 12, $type, 'F2', 8);

                $this->setFillColor(0.1, 0.1, 0.1);
                $this->drawText($this->leftMargin + 130, $this->currentY - 12, $title, 'F2', 8);

                $this->setFillColor(0.35, 0.35, 0.35);
                $this->drawText($this->leftMargin + 310, $this->currentY - 12, $detail, 'F1', 7.5);

                $this->currentY -= 18;
            }
        }

        $this->currentY -= 20;
        $this->checkPageBreak(80);

        // Firmas y Cierre
        $this->setFillColor(0.08, 0.08, 0.1);
        $this->drawLine($this->leftMargin + 40, $this->currentY - 40, $this->leftMargin + 200, $this->currentY - 40, 1);
        $this->drawLine($this->leftMargin + 300, $this->currentY - 40, $this->leftMargin + 460, $this->currentY - 40, 1);

        $this->setFillColor(0.3, 0.3, 0.3);
        $this->drawText($this->leftMargin + 70, $this->currentY - 52, 'Firma Docente Titular', 'F1', 8.5);
        $this->drawText($this->leftMargin + 325, $this->currentY - 52, 'Firma Responsable de Control', 'F1', 8.5);

        return $this->buildPdf();
    }

    private function buildPdf(): string
    {
        $numPages = count($this->pages);
        $objects = [];
        $offsets = [];

        // 1: Catalog
        $objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";

        // 2: Pages root
        $kids = [];
        for ($i = 0; $i < $numPages; $i++) {
            $pageObjId = 3 + ($i * 2);
            $kids[] = "{$pageObjId} 0 R";
        }
        $kidsStr = implode(' ', $kids);
        $objects[2] = "<< /Type /Pages /Kids [{$kidsStr}] /Count {$numPages} >>";

        // Fonts
        $font1Id = 3 + ($numPages * 2);
        $font2Id = $font1Id + 1;
        $objects[$font1Id] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>";
        $objects[$font2Id] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>";

        for ($i = 0; $i < $numPages; $i++) {
            $pageObjId = 3 + ($i * 2);
            $contentObjId = $pageObjId + 1;
            $stream = $this->pages[$i];
            $streamLen = strlen($stream);

            $objects[$pageObjId] = sprintf(
                "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Contents %d 0 R /Resources << /Font << /F1 %d 0 R /F2 %d 0 R >> >> >>",
                $this->pageWidth,
                $this->pageHeight,
                $contentObjId,
                $font1Id,
                $font2Id
            );

            $objects[$contentObjId] = sprintf(
                "<< /Length %d >>\nstream\n%sendstream",
                $streamLen,
                $stream
            );
        }

        // Build binary output with xref
        $out = "%PDF-1.4\n";
        $totalObjs = count($objects);
        ksort($objects);

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($out);
            $out .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($out);
        $out .= sprintf("xref\n0 %d\n0000000000 65535 f \n", $totalObjs + 1);
        for ($i = 1; $i <= $totalObjs; $i++) {
            $out .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }

        $out .= sprintf(
            "trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF",
            $totalObjs + 1,
            $xrefOffset
        );

        return $out;
    }
}
