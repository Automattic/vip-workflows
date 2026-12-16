<?php
/**
 * Shortcode attribute preservation through real WordPress sanitization.
 *
 * @package VIPWorkflows\Tests\Integration
 */

declare( strict_types=1 );

namespace VIPWorkflows\Tests\Integration;

use VIPWorkflows\Abilities\Agents\StageAgent;

require_once dirname( __DIR__, 3 ) . '/includes/abilities/agents/class-stage-agent.php';

class StageAgentShortcodeEdgeCasesNormalizationIntegrationTest extends TestCase
{
    /**
     * Attribute values that a version of kses has changed or can change.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public function provide_attribute_normalization(): array
    {
        $values = array(
            'bare ampersand'       => 'A & B',
            'encoded ampersand'    => 'A &amp; B',
            'nonbreaking space'    => 'A &nbsp; B',
            'double quote entity'  => '&quot;hello&quot;',
            'apostrophe entity'    => '&apos;hello&apos;',
            'decimal entity'       => '&#39;hello&#39;',
            'padded decimal'       => '&#039;hello&#039;',
            'hexadecimal entity'   => '&#x27;hello&#x27;',
            'literal Unicode'      => '©',
            'less than comparison' => '2 < 3',
            'greater comparison'   => '3 > 2',
            'URL query'            => 'https://example.org/?a=1&b=2',
            'encoded URL query'    => 'https://example.org/?a=1&amp;b=2',
            'inline emphasis'      => '<em>hello</em>',
            'inline link'          => '<a href="https://example.org">hello</a>',
            'newline'              => "line one\nline two",
            'unknown entity'       => 'A &unknown; B',
            'nested ampersand'     => 'A &amp;amp; B',
        );

        $cases = array();
        foreach ( $values as $name => $value ) {
            $cases[ $name . ' registered' ]   = array( $value, true );
            $cases[ $name . ' unregistered' ] = array( $value, false );
        }
        return $cases;
    }

    /**
     * Entity spellings reach shortcode callbacks literally. Apart from the
     * accepted ampersand equivalence, the guard must refuse an edit when
     * sanitization changes what the callback receives, and must not refuse
     * when sanitization changes nothing.
     *
     * How kses treats each value depends on the WordPress version, so this
     * test reads the answer from the WordPress it runs on: the token before
     * and after `wp_kses_post()`, and the attributes the callback gets from
     * each.
     *
     * @dataProvider provide_attribute_normalization
     */
    public function test_attribute_normalization_preserves_the_guard( string $value, bool $registered ): void
    {
        $tag      = 'normalization_promo';
        $token    = "[" . $tag . " title='" . $value . "']";
        $before   = '<p>The board aproved the proposal after reviewing the detailed report from the committee.</p>' . $token;
        $filtered = wp_kses_post( $token );
        $this->assertFalse( shortcode_exists( $tag ) );

        add_shortcode( $tag, static fn( $attributes ) => wp_json_encode( $attributes ) );
        try {
            $ampersands             = static fn( string $text ): string => str_replace( '&amp;', '&', $text );
            $token_changed          = $ampersands( $token ) !== $ampersands( $filtered );
            $callback_input_changed = $ampersands( do_shortcode( $token ) ) !== $ampersands( do_shortcode( $filtered ) );
            if ( ! $registered ) {
                remove_shortcode( $tag );
            }

            $report = StageAgent::measure_rewrite( $before, str_replace( 'aproved', 'approved', $before ) );

            if ( $callback_input_changed ) {
                $this->assertTrue( $report['unpreservable_markup'], 'Refusal must protect a real change to callback input.' );
            }
            if ( ! $token_changed ) {
                $this->assertFalse( $report['unpreservable_markup'], 'Sanitization changed nothing but the spelling of an ampersand.' );
            }
            $this->assertFalse( $report['controls_changed'], 'The model only corrected the prose.' );
            $this->assertSame( $report['unpreservable_markup'] ? array( 'unpreservable_markup' ) : array(), StageAgent::copy_edit_violations( $report, 15 ) );
            $this->assertSame( wp_kses_post( str_replace( 'aproved', 'approved', $before ) ), $report['content'] );
        } finally {
            remove_shortcode( $tag );
        }
    }
}
