<?php

namespace Tests\Unit;

use App\Services\Ai\AnalysisAdviceResultGuard;
use App\Services\Pdf\DocxTextExtractor;
use App\Support\SafeAiError;
use Tests\TestCase;
use UnexpectedValueException;
use ZipArchive;

class CvUploadHardeningTest extends TestCase
{
    public function test_docx_extractor_reads_paragraphs_tables_headers_and_content_controls(): void
    {
        $tmpPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sirati_test_'.bin2hex(random_bytes(6)).'.docx';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tmpPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zip->addFromString('word/header1.xml', '<?xml version="1.0" encoding="UTF-8"?><w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:p><w:r><w:t>أحمد السبيعي — الرياض</w:t></w:r></w:p></w:hdr>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:sdt><w:sdtContent><w:p><w:r><w:t>الخبرات المهنية</w:t></w:r></w:p></w:sdtContent></w:sdt><w:tbl><w:tr><w:tc><w:p><w:r><w:t>Laravel Backend Engineer</w:t></w:r></w:p></w:tc></w:tr></w:tbl></w:body></w:document>');
        $zip->close();

        try {
            $text = (new DocxTextExtractor)->extract($tmpPath);
            $this->assertNotNull($text);
            $this->assertStringContainsString('أحمد السبيعي — الرياض', $text);
            $this->assertStringContainsString('الخبرات المهنية', $text);
            $this->assertStringContainsString('Laravel Backend Engineer', $text);
        } finally {
            @unlink($tmpPath);
        }
    }

    public function test_docx_extractor_rejects_arbitrary_zip_without_ooxml_parts(): void
    {
        $tmpPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sirati_not_docx_'.bin2hex(random_bytes(6)).'.docx';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tmpPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('evil.txt', 'not a docx');
        $zip->close();

        try {
            $this->assertNull((new DocxTextExtractor)->extract($tmpPath));
        } finally {
            @unlink($tmpPath);
        }
    }

    public function test_analysis_advice_result_guard_rejects_empty_and_accepts_structured_payload(): void
    {
        $valid = AnalysisAdviceResultGuard::enforce([
            'executive_summary' => 'سيرة قوية مع فرص تحسين في الأرقام.',
            'top_priorities' => ['إضافة نسب الإنجاز'],
        ]);
        $this->assertSame('سيرة قوية مع فرص تحسين في الأرقام.', $valid['executive_summary']);

        $this->expectException(UnexpectedValueException::class);
        AnalysisAdviceResultGuard::enforce(['warnings' => ['Only a warning'], 'executive_summary' => '   ', 'top_priorities' => []]);
    }

    public function test_docx_extractor_skips_mc_fallback_to_avoid_duplicating_textboxes(): void
    {
        $tmpPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sirati_mc_'.bin2hex(random_bytes(6)).'.docx';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tmpPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zip->addFromString(
            'word/document.xml',
            '<?xml version="1.0" encoding="UTF-8"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006">'
            .'<w:body><w:p><mc:AlternateContent>'
            .'<mc:Choice><w:txbxContent><w:p><w:r><w:t>Unique Textbox Skill</w:t></w:r></w:p></w:txbxContent></mc:Choice>'
            .'<mc:Fallback><w:txbxContent><w:p><w:r><w:t>Unique Textbox Skill</w:t></w:r></w:p></w:txbxContent></mc:Fallback>'
            .'</mc:AlternateContent></w:p></w:body></w:document>'
        );
        $zip->close();

        try {
            $text = (new DocxTextExtractor)->extract($tmpPath);
            $this->assertNotNull($text);
            $this->assertSame(1, substr_count($text, 'Unique Textbox Skill'));
        } finally {
            @unlink($tmpPath);
        }
    }

    public function test_safe_ai_error_preserves_cv_too_long_prefix_and_regional_english(): void
    {
        $en = SafeAiError::sanitize('cv_too_long: raw trace', 'en-US');
        $ar = SafeAiError::sanitize('cv_too_long: raw trace', 'ar');

        $this->assertNotNull($en);
        $this->assertStringStartsWith('cv_too_long:', $en);
        $this->assertStringContainsString('too long', $en);
        $this->assertNotNull($ar);
        $this->assertStringStartsWith('cv_too_long:', $ar);
    }
}
