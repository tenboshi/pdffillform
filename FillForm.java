import java.io.*;
import java.util.*;

import com.itextpdf.forms.PdfAcroForm;
import com.itextpdf.forms.PdfPageFormCopier;
import com.itextpdf.forms.fields.PdfFormField;
import com.itextpdf.io.image.ImageData;
import com.itextpdf.io.image.ImageDataFactory;
import com.itextpdf.io.source.ByteArrayOutputStream;
import com.itextpdf.kernel.geom.Rectangle;
import com.itextpdf.kernel.pdf.*;
import com.itextpdf.kernel.pdf.annot.PdfAnnotation;
import com.itextpdf.kernel.pdf.canvas.PdfCanvas;
import com.itextpdf.layout.Canvas;
import com.itextpdf.layout.Document;
import com.itextpdf.layout.element.Image;

import net.arnx.jsonic.JSON;

public class FillForm {

    // ===============================
    // .env ローダー
    // ===============================
    static class EnvLoader {
        public static Map<String, String> load(String path) {
            Map<String, String> env = new HashMap<>();

            File file = new File(path);
            if (!file.exists()) return env;

            try (BufferedReader br = new BufferedReader(new FileReader(file))) {
                String line;

                while ((line = br.readLine()) != null) {
                    line = line.trim();

                    if (line.isEmpty() || line.startsWith("#")) continue;

                    int idx = line.indexOf('=');
                    if (idx < 0) continue;

                    String key = line.substring(0, idx).trim();
                    String value = line.substring(idx + 1).trim();

                    env.put(key, value);
                }

            } catch (Exception e) {
                throw new RuntimeException(".env読み込み失敗", e);
            }

            return env;
        }
    }

    // ===============================
    // main
    // ===============================
    public static void main(String[] args) throws Exception {

        InputStream in = System.in;
        OutputStream out = System.out;

        if (args.length >= 1) {
            in = new FileInputStream(args[0]);
        }
        if (args.length >= 2) {
            out = new FileOutputStream(args[1]);
        }

        // JSON読み込み（元のフォーマット）
        List<Map<String, Object>> list =
                JSON.decode(in, List.class);

        // ===============================
        // .env 読み込み
        // ===============================
        Map<String, String> env = EnvLoader.load(".env");

        // 環境変数優先
        String userPass = System.getenv().getOrDefault(
                "PDF_USER_PASSWORD",
                env.getOrDefault("PDF_USER_PASSWORD", "")
        );

        String ownerPass = System.getenv().getOrDefault(
                "PDF_OWNER_PASSWORD",
                env.getOrDefault("PDF_OWNER_PASSWORD", "")
        );

        if (ownerPass == null || ownerPass.isEmpty()) {
            throw new RuntimeException("ownerPassword未設定（.env または環境変数）");
        }

        int permissions = EncryptionConstants.ALLOW_PRINTING
                | EncryptionConstants.ALLOW_FILL_IN;

        int encryptionType = EncryptionConstants.ENCRYPTION_AES_128;

        // permissions
        String permStr = System.getenv().getOrDefault(
                "PDF_PERMISSIONS",
                env.get("PDF_PERMISSIONS")
        );

        if (permStr != null) {
            permissions = 0;
            for (String p : permStr.split(",")) {
                switch (p.trim()) {
                    case "PRINT":
                        permissions |= EncryptionConstants.ALLOW_PRINTING;
                        break;
                    case "FILL":
                        permissions |= EncryptionConstants.ALLOW_FILL_IN;
                        break;
                    case "COPY":
                        permissions |= EncryptionConstants.ALLOW_COPY;
                        break;
                }
            }
        }

        // encryption
        String enc = System.getenv().getOrDefault(
                "PDF_ENCRYPTION",
                env.get("PDF_ENCRYPTION")
        );

        if ("AES256".equalsIgnoreCase(enc)) {
            encryptionType = EncryptionConstants.ENCRYPTION_AES_256;
        }

        WriterProperties properties = new WriterProperties();
        properties.setStandardEncryption(
                userPass.getBytes(),
                ownerPass.getBytes(),
                permissions,
                encryptionType
        );

        PdfWriter writer = new PdfWriter(out, properties);
        writer.setSmartMode(true);

        PdfDocument pdfDoc = new PdfDocument(writer);

        try (Document doc = new Document(pdfDoc)) {

            for (Map<String, Object> block : list) {

                String pdfPath = (String) block.get("template");
                File templateFile = new File(pdfPath);

                if (!templateFile.canRead()) {
                    throw new RuntimeException("テンプレート読めない: " + pdfPath);
                }

                List<Map<String, String>> paramsList =
                        (List<Map<String, String>>) block.get("params");

                for (Map<String, String> map : paramsList) {
                    fill(pdfDoc, pdfPath, map);
                }
            }
        }

        pdfDoc.close();
    }

    // ===============================
    // 安全な画像埋め込み（完全版）
    // ===============================
    private static void addImageToField(
            PdfDocument pdfDoc,
            PdfFormField field,
            String imagePath) {

        try {
            PdfAnnotation widget = field.getWidgets().get(0);

            PdfPage page = widget.getPage();
            Rectangle rect = widget.getRectangle().toRectangle();

            float x = rect.getLeft();
            float y = rect.getBottom();
            float width = rect.getWidth();
            float height = rect.getHeight();

            ImageData imageData = ImageDataFactory.create(imagePath);
            Image image = new Image(imageData);

            float imgW = image.getImageWidth();
            float imgH = image.getImageHeight();

            float scale = Math.min(width / imgW, height / imgH);
            image.scaleAbsolute(imgW * scale, imgH * scale);

            float offsetX = (width - image.getImageScaledWidth()) / 2;
            float offsetY = (height - image.getImageScaledHeight()) / 2;

            int pageNumber = pdfDoc.getPageNumber(page);

            image.setFixedPosition(
                    pageNumber,
                    x + offsetX,
                    y + offsetY
            );

            PdfCanvas pdfCanvas = new PdfCanvas(page);
            Canvas canvas = new Canvas(pdfCanvas, page.getPageSize());
            canvas.add(image);
            canvas.close();

        } catch (Exception e) {
            throw new RuntimeException("画像埋め込み失敗: " + imagePath, e);
        }
    }

    // ===============================
    // フィル処理
    // ===============================
    private static void fill(
            PdfDocument pdfDoc,
            String pdfPath,
            Map<String, String> map) {

        try {
            PdfReader reader = new PdfReader(pdfPath);

            ByteArrayOutputStream baos = new ByteArrayOutputStream();
            PdfDocument inner = new PdfDocument(reader, new PdfWriter(baos));

            PdfAcroForm form = PdfAcroForm.getAcroForm(inner, true);
            Map<String, PdfFormField> fields = form.getFormFields();

            for (String key : map.keySet()) {
                String value = map.get(key);

                if (fields.containsKey(key)) {

                    if (value != null && value.startsWith("image:")) {
                        String imagePath = value.substring(6);

                        addImageToField(inner, fields.get(key), imagePath);

                        fields.get(key).setReadOnly(true);

                    } else {
                        fields.get(key).setValue(value == null ? "" : value);
                    }

                    if (fields.get(key).isReadOnly()) {
                        form.partialFormFlattening(key);
                    }
                }
            }

            form.flattenFields();
            inner.close();

            inner = new PdfDocument(
                    new PdfReader(new ByteArrayInputStream(baos.toByteArray()))
            );

            inner.copyPagesTo(
                    1,
                    inner.getNumberOfPages(),
                    pdfDoc,
                    new PdfPageFormCopier()
            );

            inner.close();

        } catch (Exception e) {
            e.printStackTrace();
            System.exit(1);
        }
    }
}