# FillForm.php

iText7（AGPL）を使用した `FillForm.java` を、ライセンス問題なく使える
PHP製ツールに移植したものです。

## ライセンス構成

| ライブラリ | ライセンス | 用途 |
|---|---|---|
| plusforta/pdf-forms | MIT | AcroFormフィールド記入・flatten |
| setasign/fpdi | MIT | PDFページのインポート・結合 |
| setasign/fpdi-tcpdf | MIT | FPDI + TCPDFブリッジ |
| tecnickcom/tcpdf | LGPL 3.0 | PDF生成基盤 |

**AGPL感染なし。商用利用可。**

---

## インストール

```bash
composer install
```

### オプション外部コマンド

| コマンド | 用途 | 必須か |
|---|---|---|
| `pdftk` | 画像フィールド座標取得・PDF結合フォールバック | 画像埋め込み時に推奨 |
| `qpdf`  | AES-128暗号化（印刷・フォーム記入のみ許可） | 暗号化が必要な場合のみ |

```bash
# Ubuntu / Debian
sudo apt install pdftk qpdf

# macOS (Homebrew)
brew install pdftk-java qpdf
```

---

## 使い方

### 標準入力 → 標準出力

```bash
php FillForm.php < data.json > output.pdf
```

### ファイル引数で指定

```bash
php FillForm.php data.json output.pdf
```

---

## JSON フォーマット

```json
[
  {
    "template": "path/to/template.pdf",
    "params": [
      {
        "name":    "山田 太郎",
        "date":    "2026-04-24",
        "photo":   "image:path/to/photo.jpg"
      },
      {
        "name":    "鈴木 花子",
        "date":    "2026-04-24",
        "photo":   "image:path/to/photo2.png"
      }
    ]
  },
  {
    "template": "path/to/another_template.pdf",
    "params": [
      { "field1": "値1" }
    ]
  }
]
```

- **`template`**: テンプレートPDFのパス
- **`params`**: フィールド名 → 値の連想配列の配列。1要素 = 1ページ出力。
- **`"image:path"`**: 値が `image:` で始まる場合、そのフィールドの位置に画像を埋め込む。

---

## Java版からの変更点

| 項目 | Java版 (iText7) | PHP版 |
|---|---|---|
| ライセンス | AGPL（商用利用時は有償） | MIT/LGPL（商用無料） |
| AcroFormフィールド記入 | `PdfFormField.setValue()` | `PdfForm::fill()` |
| フォームflatten | `form.flattenFields()` | `->flatten()` |
| 画像埋め込み | `PdfCanvas` + `Canvas` | FPDI + TCPDF `Image()` |
| PDF結合 | `copyPagesTo()` | FPDI `importPage()` / pdftk |
| 暗号化 | iText `WriterProperties` AES-128 | qpdf コマンド（オプション） |
| 画像座標取得 | `field.getWidgets().get(0).getRectangle()` | `pdftk dump_data_fields_utf8` |

### 制限事項

- **XFAフォーム非対応**（plusforta/pdf-formsの制限）。XFAはAcroFormに変換してください。
- **画像埋め込み**はpdftkがインストールされている環境で有効。pdftkなしの場合はスキップされます。
- **暗号化**はqpdfが必要。不要な場合は `FillForm.php` の `USE_QPDF_ENCRYPT` を `false` のままにしてください。

---

## Laravelからの呼び出し例

```php
// app/Services/PdfFillService.php

class PdfFillService
{
    public function fill(array $blocks): string
    {
        $json    = json_encode($blocks, JSON_UNESCAPED_UNICODE);
        $script  = base_path('tools/FillForm.php');

        $process = proc_open(
            ['php', $script],
            [
                0 => ['pipe', 'r'],  // stdin
                1 => ['pipe', 'w'],  // stdout
                2 => ['pipe', 'w'],  // stderr
            ],
            $pipes
        );

        fwrite($pipes[0], $json);
        fclose($pipes[0]);

        $pdfBytes = stream_get_contents($pipes[1]);
        $stderr   = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            throw new \RuntimeException("FillForm failed: {$stderr}");
        }

        return $pdfBytes;
    }
}
```
