<?php
/**
 * FillForm.php
 *
 * PDFフォームに値を埋めて出力（Apache PDFBox版 FillForm.java の PHP移植）
 * マルチページ対応（テンプレートを複製して追加を繰り返す）
 *
 * 依存ライブラリ（Composerで導入）:
 *   plusforta/pdf-forms     - AcroFormフィールド記入・flatten
 *   setasign/fpdi           - PDFページのマージ（FPDI）
 *   tecnickcom/tcpdf        - PDF生成基盤（FPDI依存）
 *
 * Usage:
 *   標準入力/標準出力:
 *     php FillForm.php < data.json > output.pdf
 *   パラメータで指定:
 *     php FillForm.php data.json output.pdf
 *
 * JSON Format:
 * [
 *   {
 *     "template": "テンプレート.pdf",
 *     "params": [
 *       { "field": "value", ... },
 *       { "field": "image:path/to/image.png", ... },
 *       ...
 *     ]
 *   },
 *   ...
 * ]
 *
 * "value"が"image:path/to/image"の場合、該当フィールドのエリアに画像を埋め込む。
 *
 * 暗号化: AES-128相当（owner password設定、印刷・フォーム記入のみ許可）
 *   ※ PHP純正PDFライブラリの暗号化はqpdf/pdftk連携を推奨。
 *     本スクリプトではオプションとして qpdf コマンドによる後処理に対応。
 *
 * @author ported from FillForm.java (iText7) to PHP (plusforta/pdf-forms + FPDI)
 */

// =========================================================
// 定数・設定
// =========================================================
define('OWNER_PASSWORD', 'CertificatePdf596!3');
define('USER_PASSWORD',  '');
// qpdfコマンドで暗号化する場合 true（qpdfがインストールされている必要あり）
define('USE_QPDF_ENCRYPT', false);

// =========================================================
// autoload
// =========================================================
$autoloadCandidates = [
    __DIR__ . '/vendor/autoload.php',
    __DIR__ . '/../vendor/autoload.php',
];
$autoloaded = false;
foreach ($autoloadCandidates as $autoload) {
    if (file_exists($autoload)) {
        require_once $autoload;
        $autoloaded = true;
        break;
    }
}
if (!$autoloaded) {
    fwrite(STDERR, "Error: vendor/autoload.php が見つかりません。\n");
    fwrite(STDERR, "composer install を実行してください。\n");
    exit(1);
}

use PlusForta\PdfForms\PdfForm;

// =========================================================
// メイン処理
// =========================================================
try {
    // 引数処理
    $jsonInput  = null;
    $pdfOutput  = null;

    if (isset($argv[1])) {
        if (!is_readable($argv[1])) {
            throw new \RuntimeException("JSONファイルを読み込めません: {$argv[1]}");
        }
        $jsonInput = file_get_contents($argv[1]);
    } else {
        $jsonInput = stream_get_contents(STDIN);
    }

    if (isset($argv[2])) {
        $pdfOutput = $argv[2];
    }

    // JSONデコード
    $list = json_decode($jsonInput, true);
    if (!is_array($list)) {
        throw new \RuntimeException('JSONのデコードに失敗しました: ' . json_last_error_msg());
    }

    // 全ブロックを処理してページPDFバイト列を収集
    $pageBytesList = [];

    foreach ($list as $block) {
        $pdfPath   = $block['template'] ?? null;
        $paramsList = $block['params']  ?? [];

        if (!$pdfPath || !is_readable($pdfPath)) {
            throw new \RuntimeException("テンプレートファイルを読み込めません: {$pdfPath}");
        }
        if (!is_array($paramsList)) {
            throw new \RuntimeException("params は配列である必要があります");
        }

        foreach ($paramsList as $params) {
            $pageBytesList[] = fillTemplate($pdfPath, $params);
        }
    }

    // 全ページを1つのPDFに結合
    $mergedBytes = mergePages($pageBytesList);

    // 暗号化（qpdf使用時）
    if (USE_QPDF_ENCRYPT) {
        $mergedBytes = encryptWithQpdf($mergedBytes, USER_PASSWORD, OWNER_PASSWORD);
    }

    // 出力
    if ($pdfOutput !== null) {
        file_put_contents($pdfOutput, $mergedBytes);
    } else {
        // stdout へバイナリ出力
        fwrite(STDOUT, $mergedBytes);
    }

} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    fwrite(STDERR, $e->getTraceAsString() . "\n");
    exit(1);
}

exit(0);

// =========================================================
// テンプレートにデータを埋め込み、flatten済みPDFバイト列を返す
// =========================================================
/**
 * @param string $pdfPath テンプレートPDFパス
 * @param array<string,string> $params フィールド名 => 値 の連想配列
 * @return string flatten済みPDFのバイト列
 */
function fillTemplate(string $pdfPath, array $params): string
{
    // 通常フィールド（テキスト等）と画像フィールドを分離
    $textFields  = [];
    $imageFields = []; // ['field' => fieldName, 'path' => imagePath]

    foreach ($params as $key => $value) {
        if ($value !== null && str_starts_with((string)$value, 'image:')) {
            $imagePath = substr($value, 6);
            $imageFields[] = ['field' => $key, 'path' => $imagePath];
        } else {
            $textFields[$key] = ($value === null) ? '' : (string)$value;
        }
    }

    // --- Step1: plusforta/pdf-forms でテキストフィールドを記入 & flatten ---
    $tempFile = tempnam(sys_get_temp_dir(), 'fillform_') . '.pdf';

    try {
        $form = PdfForm::open($pdfPath);

        if (!empty($textFields)) {
            $form->fill($textFields);
        }

        // すべてflatten（編集不可にして座標を確定させる）
        $form->flatten()->save($tempFile);

        $pdfBytes = file_get_contents($tempFile);

    } finally {
        if (file_exists($tempFile)) {
            @unlink($tempFile);
        }
    }

    // --- Step2: 画像フィールドの処理 ---
    // flatten後のPDFに対して、元テンプレートのフィールド座標を参照して画像を合成
    if (!empty($imageFields)) {
        $pdfBytes = embedImages($pdfBytes, $pdfPath, $imageFields);
    }

    return $pdfBytes;
}

// =========================================================
// 画像をPDFの指定座標に埋め込む
// =========================================================
/**
 * flatten済みPDFに対し、元テンプレートのフォームフィールド座標を読み取り
 * 該当位置に画像を合成して返す。
 *
 * PDFの座標系はポイント単位・左下原点。
 * GDライブラリを使って画像をPDFのポイント座標に貼り付けるには
 * pdftk/gs等が必要なため、ここでは「画像をPDFページ上に
 * setasign/fpdi + tcpdf で重ね書き」する手法を採用。
 *
 * @param string $pdfBytes     対象PDFのバイト列
 * @param string $templatePath 元テンプレートのパス（フィールド座標取得用）
 * @param array  $imageFields  [['field'=>fieldName, 'path'=>imagePath], ...]
 * @return string 画像合成後PDFのバイト列
 */
function embedImages(string $pdfBytes, string $templatePath, array $imageFields): string
{
    // フィールド座標をテンプレートから取得
    $fieldRects = extractFieldRects($templatePath, array_column($imageFields, 'field'));

    if (empty($fieldRects)) {
        // 座標取得失敗時はそのまま返す
        fwrite(STDERR, "Warning: 画像フィールドの座標を取得できませんでした\n");
        return $pdfBytes;
    }

    // FPDI + TCPDF で既存PDFに画像を重ね書き
    if (!class_exists(\setasign\Fpdi\Tcpdf\Fpdi::class)) {
        fwrite(STDERR, "Warning: setasign/fpdi-tcpdf が未インストールのため画像埋め込みをスキップします\n");
        return $pdfBytes;
    }

    $tempSrc = tempnam(sys_get_temp_dir(), 'fillform_src_') . '.pdf';
    $tempDst = tempnam(sys_get_temp_dir(), 'fillform_dst_') . '.pdf';
    file_put_contents($tempSrc, $pdfBytes);

    try {
        $pdf = new \setasign\Fpdi\Tcpdf\Fpdi();
        $pdf->SetAutoPageBreak(false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);

        $pageCount = $pdf->setSourceFile($tempSrc);

        for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
            $tplIdx = $pdf->importPage($pageNo);
            $size   = $pdf->getTemplateSize($tplIdx);

            // ページサイズ（mm換算）
            $pdf->AddPage(
                $size['width'] > $size['height'] ? 'L' : 'P',
                [$size['width'], $size['height']]
            );
            $pdf->useTemplate($tplIdx, 0, 0, $size['width'], $size['height']);

            // このページに対応する画像を貼り付け
            foreach ($imageFields as $imgField) {
                $fieldName = $imgField['field'];
                $imagePath = $imgField['path'];

                if (!isset($fieldRects[$fieldName])) {
                    continue;
                }
                if (!is_readable($imagePath)) {
                    fwrite(STDERR, "Warning: 画像ファイルが読み込めません: {$imagePath}\n");
                    continue;
                }

                $rect = $fieldRects[$fieldName];
                // PDFポイント → mm変換 (1pt = 0.352778mm)
                // PDFの座標系: 左下原点 → FPDIは左上原点
                $pageHeightPt = $size['height'] / 0.352778;
                $xMm     = $rect['x']      * 0.352778;
                $yMm     = ($pageHeightPt - $rect['y'] - $rect['height']) * 0.352778;
                $wMm     = $rect['width']  * 0.352778;
                $hMm     = $rect['height'] * 0.352778;

                // アスペクト比を保ちながらフィット
                [$fitW, $fitH, $offsetX, $offsetY] = calcFitRect(
                    $imagePath, $wMm, $hMm
                );

                $pdf->Image(
                    $imagePath,
                    $xMm + $offsetX,
                    $yMm + $offsetY,
                    $fitW,
                    $fitH,
                    '',   // type: 自動判別
                    '',
                    '',
                    true,
                    300
                );
            }
        }

        $pdfBytes = $pdf->Output($tempDst, 'S'); // 'S' = 文字列として返す

    } finally {
        if (file_exists($tempSrc)) { @unlink($tempSrc); }
        if (file_exists($tempDst)) { @unlink($tempDst); }
    }

    return $pdfBytes;
}

// =========================================================
// テンプレートPDFからフォームフィールドの座標を取得
// =========================================================
/**
 * plusforta/pdf-forms の内部パーサを利用してフィールド矩形を取得する。
 * ライブラリが座標APIを公開していない場合は pdftk dump_data_fields にフォールバック。
 *
 * @param string   $templatePath
 * @param string[] $fieldNames
 * @return array<string, array{x:float, y:float, width:float, height:float}>
 */
function extractFieldRects(string $templatePath, array $fieldNames): array
{
    $rects = [];

    // --- 方法1: pdftk dump_data_fields_utf8 でフィールド情報を取得 ---
    if (commandExists('pdftk')) {
        $output = shell_exec(
            'pdftk ' . escapeshellarg($templatePath) . ' dump_data_fields_utf8 2>/dev/null'
        );
        if ($output) {
            $rects = parsePdftkFieldRects($output, $fieldNames);
        }
    }

    // --- 方法2: pdfinfo / pdfdetach (gs) フォールバック ---
    // 他の手段でも取得できない場合は空を返す（画像埋め込みはスキップ）

    return $rects;
}

/**
 * pdftk dump_data_fields の出力からフィールド矩形を解析する
 * FieldRect は "llx lly urx ury" 形式（左下・右上、ポイント単位）
 */
function parsePdftkFieldRects(string $output, array $fieldNames): array
{
    $rects  = [];
    $blocks = preg_split('/---\s*\n/', $output);

    foreach ($blocks as $block) {
        $nameMatch = [];
        $rectMatch = [];
        if (!preg_match('/FieldName:\s*(.+)/u', $block, $nameMatch)) {
            continue;
        }
        $name = trim($nameMatch[1]);
        if (!in_array($name, $fieldNames, true)) {
            continue;
        }
        // FieldRect: llx lly urx ury
        if (preg_match('/FieldRect:\s*([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)/', $block, $rectMatch)) {
            $llx = (float)$rectMatch[1];
            $lly = (float)$rectMatch[2];
            $urx = (float)$rectMatch[3];
            $ury = (float)$rectMatch[4];
            $rects[$name] = [
                'x'      => $llx,
                'y'      => $lly,
                'width'  => $urx - $llx,
                'height' => $ury - $lly,
            ];
        }
    }

    return $rects;
}

// =========================================================
// 画像をアスペクト比保持でフィット計算
// =========================================================
/**
 * @return array{0:float, 1:float, 2:float, 3:float} [fitW, fitH, offsetX, offsetY] (mm)
 */
function calcFitRect(string $imagePath, float $rectW, float $rectH): array
{
    $size = @getimagesize($imagePath);
    if (!$size || $size[0] === 0 || $size[1] === 0) {
        return [$rectW, $rectH, 0.0, 0.0];
    }

    $imgW = $size[0];
    $imgH = $size[1];
    $imgAspect  = $imgW / $imgH;
    $rectAspect = $rectW / $rectH;

    if ($imgAspect > $rectAspect) {
        // 幅基準
        $fitW = $rectW;
        $fitH = $rectW / $imgAspect;
    } else {
        // 高さ基準
        $fitH = $rectH;
        $fitW = $rectH * $imgAspect;
    }

    $offsetX = ($rectW - $fitW) / 2.0;
    $offsetY = ($rectH - $fitH) / 2.0;

    return [$fitW, $fitH, $offsetX, $offsetY];
}

// =========================================================
// 複数PDFのバイト列を1つのPDFに結合
// =========================================================
/**
 * setasign/fpdi を使って複数PDFページを1つに結合する
 *
 * @param string[] $pageBytesList
 * @return string
 */
function mergePages(array $pageBytesList): string
{
    if (count($pageBytesList) === 1) {
        return $pageBytesList[0];
    }

    // FPDIが使える場合
    if (class_exists(\setasign\Fpdi\Tcpdf\Fpdi::class)) {
        return mergeWithFpdi($pageBytesList);
    }

    // フォールバック: pdftk
    if (commandExists('pdftk')) {
        return mergeWithPdftk($pageBytesList);
    }

    // どちらもなければ最初のページのみ返す（警告付き）
    fwrite(STDERR, "Warning: PDFのマージには setasign/fpdi または pdftk が必要です\n");
    return $pageBytesList[0];
}

/**
 * FPDI + TCPDF でPDFを結合
 */
function mergeWithFpdi(array $pageBytesList): string
{
    $pdf = new \setasign\Fpdi\Tcpdf\Fpdi();
    $pdf->SetAutoPageBreak(false);
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);

    foreach ($pageBytesList as $pdfBytes) {
        $tempFile = tempnam(sys_get_temp_dir(), 'fillform_merge_') . '.pdf';
        file_put_contents($tempFile, $pdfBytes);

        try {
            $pageCount = $pdf->setSourceFile($tempFile);
            for ($i = 1; $i <= $pageCount; $i++) {
                $tplIdx = $pdf->importPage($i);
                $size   = $pdf->getTemplateSize($tplIdx);
                $pdf->AddPage(
                    $size['width'] > $size['height'] ? 'L' : 'P',
                    [$size['width'], $size['height']]
                );
                $pdf->useTemplate($tplIdx, 0, 0, $size['width'], $size['height']);
            }
        } finally {
            @unlink($tempFile);
        }
    }

    return $pdf->Output('', 'S');
}

/**
 * pdftk でPDFを結合
 */
function mergeWithPdftk(array $pageBytesList): string
{
    $tempFiles = [];
    foreach ($pageBytesList as $bytes) {
        $f = tempnam(sys_get_temp_dir(), 'fillform_merge_') . '.pdf';
        file_put_contents($f, $bytes);
        $tempFiles[] = $f;
    }
    $tempOut = tempnam(sys_get_temp_dir(), 'fillform_out_') . '.pdf';

    try {
        $args = implode(' ', array_map('escapeshellarg', $tempFiles));
        $cmd  = "pdftk {$args} cat output " . escapeshellarg($tempOut) . ' 2>/dev/null';
        shell_exec($cmd);
        $result = file_get_contents($tempOut);
    } finally {
        foreach ($tempFiles as $f) { @unlink($f); }
        if (file_exists($tempOut)) { @unlink($tempOut); }
    }

    return $result ?: '';
}

// =========================================================
// qpdf による暗号化（オプション）
// =========================================================
/**
 * qpdf コマンドで AES-128 暗号化を施す
 * 印刷・フォーム記入のみ許可（元の Java コードと同等）
 */
function encryptWithQpdf(string $pdfBytes, string $userPass, string $ownerPass): string
{
    if (!commandExists('qpdf')) {
        fwrite(STDERR, "Warning: qpdf が見つかりません。暗号化をスキップします\n");
        return $pdfBytes;
    }

    $tempIn  = tempnam(sys_get_temp_dir(), 'fillform_enc_in_')  . '.pdf';
    $tempOut = tempnam(sys_get_temp_dir(), 'fillform_enc_out_') . '.pdf';
    file_put_contents($tempIn, $pdfBytes);

    try {
        $cmd = sprintf(
            'qpdf --encrypt %s %s 128 --print=full --modify=form -- %s %s 2>/dev/null',
            escapeshellarg($userPass),
            escapeshellarg($ownerPass),
            escapeshellarg($tempIn),
            escapeshellarg($tempOut)
        );
        shell_exec($cmd);
        $result = file_get_contents($tempOut);
    } finally {
        @unlink($tempIn);
        if (file_exists($tempOut)) { @unlink($tempOut); }
    }

    return $result ?: $pdfBytes;
}

// =========================================================
// ユーティリティ
// =========================================================
function commandExists(string $cmd): bool
{
    $check = shell_exec("which " . escapeshellarg($cmd) . " 2>/dev/null");
    return !empty(trim((string)$check));
}
