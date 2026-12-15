<?php

namespace Tests\Unit\Imports;

use App\Services\Import\CsvBatchParser;
use PHPUnit\Framework\TestCase;

class CsvBatchParserTest extends TestCase
{
    private const HEADERS = ['account_id', 'name', 'amount'];

    public function test_keeps_source_line_for_quoted_multiline_values_and_bom(): void
    {
        $csv = "\xEF\xBB\xBFaccount_id,name,amount\r\n1,\"first\nsecond\",10000\r\n2,last,20000\r\n";
        $result = (new CsvBatchParser)->parse($csv, self::HEADERS, 2, 1024);

        self::assertSame([], $result['errors']);
        self::assertSame([2, 4], array_column($result['rows'], 'line'));
        self::assertSame("first\nsecond", $result['rows'][0]['data']['name']);
        self::assertSame('20000', $result['rows'][1]['data']['amount']);
    }

    public function test_reports_incorrect_width_instead_of_silently_skipping_it(): void
    {
        $result = (new CsvBatchParser)->parse("account_id,name,amount\n1,good,10000\n2,bad\n", self::HEADERS, 2, 1024);

        self::assertSame([['line' => 3, 'code' => 'column_count']], $result['errors']);
        self::assertCount(1, $result['rows']);
    }

    public function test_rejects_missing_or_duplicate_headers(): void
    {
        $parser = new CsvBatchParser;
        self::assertSame([['line' => 1, 'code' => 'headers']], $parser->parse("account_id,name\n1,a\n", self::HEADERS, 2, 1024)['errors']);
        self::assertSame([['line' => 1, 'code' => 'headers']], $parser->parse("account_id,name,amount,amount\n1,a,1,2\n", self::HEADERS, 2, 1024)['errors']);
    }

    public function test_enforces_exact_byte_and_data_row_limits(): void
    {
        $parser = new CsvBatchParser;
        $csv = "account_id,name,amount\n1,a,1\n2,b,2\n";
        self::assertSame([], $parser->parse($csv, self::HEADERS, 2, strlen($csv))['errors']);
        self::assertSame([['line' => 0, 'code' => 'file_too_large']], $parser->parse($csv, self::HEADERS, 2, strlen($csv) - 1)['errors']);
        $three = $csv."3,c,3\n";
        self::assertSame([['line' => 4, 'code' => 'row_limit']], $parser->parse($three, self::HEADERS, 2, strlen($three))['errors']);
    }

    public function test_accepts_five_mib_at_the_byte_boundary_and_rejects_one_more(): void
    {
        $prefix = "account_id,name,amount\n1,";
        $suffix = ",1\n";
        $csv = $prefix.str_repeat('a', 5242880 - strlen($prefix) - strlen($suffix)).$suffix;
        $parser = new CsvBatchParser;

        self::assertSame([], $parser->parse($csv, self::HEADERS, 2, 5242880)['errors']);
        self::assertSame([['line' => 0, 'code' => 'file_too_large']], $parser->parse($csv.'x', self::HEADERS, 2, 5242880)['errors']);
    }

    public function test_rejects_invalid_utf8_before_creating_a_preview_payload(): void
    {
        $csv = "account_id,name,amount\n1,\xFF,1\n";
        self::assertSame([['line' => 0, 'code' => 'invalid_encoding']], (new CsvBatchParser)->parse($csv, self::HEADERS, 2, 1024)['errors']);
    }

    public function test_rejects_unclosed_quoted_fields_instead_of_accepting_partial_data(): void
    {
        $csv = "account_id,name,amount\n1,broken,\"10000\n";
        $result = (new CsvBatchParser)->parse($csv, self::HEADERS, 2, 1024);

        self::assertSame([['line' => 2, 'code' => 'malformed_csv']], $result['errors']);
        self::assertSame([], $result['rows']);
    }

    public function test_handles_escaped_quotes_and_rejects_text_after_closing_quote(): void
    {
        $parser = new CsvBatchParser;
        $valid = "\xEF\xBB\xBF\"account_id\",name,amount\n1,\"a \"\"quoted\"\" name\",10000\n";
        $result = $parser->parse($valid, self::HEADERS, 2, 1024);
        self::assertSame([], $result['errors']);
        self::assertSame('a "quoted" name', $result['rows'][0]['data']['name']);

        $invalid = "account_id,name,amount\n1,\"a\"extra,10000\n";
        self::assertSame([['line' => 2, 'code' => 'malformed_csv']], $parser->parse($invalid, self::HEADERS, 2, 1024)['errors']);
    }
}
