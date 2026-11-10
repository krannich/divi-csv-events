<?php
namespace DiviCsvEvents\Tests\Unit;

use DiviCsvEvents\Includes\IcsFeed;
use PHPUnit\Framework\TestCase;

final class IcsFeedTest extends TestCase {

    private function block( string $mode, string $content, array $inner = [], string $name = 'dcsve/csv-events' ): array {
        return [
            'blockName'   => $name,
            'attrs'       => [
                'csvSourceMode' => [ 'innerContent' => [ 'desktop' => [ 'value' => [ 'mode' => $mode ] ] ] ],
                'csvContent'    => [ 'innerContent' => [ 'desktop' => [ 'value' => [ 'content' => $content ] ] ] ],
            ],
            'innerBlocks' => $inner,
        ];
    }

    private function container( string $name, array $inner ): array {
        return [ 'blockName' => $name, 'attrs' => [], 'innerBlocks' => $inner ];
    }

    private function contents( array $found ): array {
        return array_map(
            static fn( $attrs ) => $attrs['csvContent']['innerContent']['desktop']['value']['content'],
            $found
        );
    }

    public function test_find_paste_blocks_recurses_into_inner_blocks(): void {
        $blocks = [
            $this->container( 'divi/section', [
                $this->container( 'divi/row', [ $this->block( 'paste', 'A' ) ] ),
            ] ),
        ];
        $this->assertSame( [ 'A' ], $this->contents( IcsFeed::find_paste_blocks( $blocks ) ) );
    }

    public function test_find_paste_blocks_ignores_file_mode_and_empty_content(): void {
        $blocks = [
            $this->block( 'file', 'X' ),
            $this->block( 'paste', '' ),
            $this->block( 'paste', 'B' ),
        ];
        $found = IcsFeed::find_paste_blocks( $blocks );
        $this->assertSame( [ 0 ], array_keys( $found ) );
        $this->assertSame( [ 'B' ], $this->contents( $found ) );
    }

    public function test_find_paste_blocks_keeps_document_order_and_duplicates(): void {
        $blocks = [
            $this->block( 'paste', 'A' ),
            $this->container( 'divi/section', [ $this->block( 'paste', 'B' ) ] ),
            $this->block( 'paste', 'A' ),
        ];
        $this->assertSame( [ 'A', 'B', 'A' ], $this->contents( IcsFeed::find_paste_blocks( $blocks ) ) );
    }

    public function test_find_paste_blocks_ignores_other_block_names(): void {
        $blocks = [ $this->block( 'paste', 'A', [], 'core/paragraph' ) ];
        $this->assertSame( [], IcsFeed::find_paste_blocks( $blocks ) );
    }
}
