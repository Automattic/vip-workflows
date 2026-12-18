<?php
/**
 * Mechanical guards for docs/guides/copy-standard.md.
 *
 * Only the rules a machine can check without judgement live here. Sentence
 * case, helper-text length and whether an error offers a way forward are
 * review questions, not assertions — a regex that tried would fail on
 * `Parse.ly`, on core's own `Pending Review`, and on every legitimate
 * exception the standard already lists.
 *
 * What is checked is what has no exceptions:
 *
 * - `Please`, which the plugin does not say.
 * - `...` where `…` belongs, the one typography rule that drifted by language.
 * - `You do not have permission`, where core says `Sorry, you are not allowed`.
 * - A paragraph. The length limits (about 50 and about 100 characters) are
 *   still review questions, but nothing a person reads runs past a ceiling
 *   well above both.
 *
 * @package VIPWorkflows\Tests\Unit
 */

declare( strict_types=1 );

namespace VIPWorkflows\Tests\Unit;

use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class CopyStandardTest extends PHPUnitTestCase
{
    private const PLUGIN_ROOT = __DIR__ . '/../../../';

    private const OWN_DIRS = array( 'includes', 'src' );

    private const EXTENSIONS = array( 'php', 'js', 'jsx' );

    private const SKIPPED_DIRS = array( 'node_modules', 'vendor', 'build', 'dist' );

    /**
     * Past this, a string a person reads is a paragraph. Well above the ~100
     * limit for errors and confirmations, so it fails on drift, not on judgement.
     */
    private const LENGTH_CEILING = 120;

    /**
     * Strings over the ceiling that no person reads in passing, by the start of
     * the string. Ability registrations under an `abilities/` directory are
     * skipped wholesale: their descriptions and schemas are written for a model.
     */
    private const LENGTH_EXEMPT = array(
        // Developer reference inside the how-to modals, opened on purpose.
        'Agents can provide research, story discovery',
        'Notification channels deliver workflow events',
        'Override get_settings_schema() to define fields',
        // `_doing_it_wrong()` notices, written for the plugin developer.
        'The permission_callback for ability',
        // The AI Workspace propose ability and kind, written for the model.
        'Records one proposed editorial workflow',
        'Nothing has been created. The person now sees',
        'When the person asks you to design or set up',
        // REST schema descriptions, read by API clients.
        'Serialized availability.',
        'Inputs collected when this transition is taken.',
        'Assignment slot key (lowercase letters, numbers, dashes and underscores).',
        'What the assignment names:',
        // AI-stage publish-boundary notice, worded in review and kept verbatim.
        'This stage is run by an agent, and Sequence settings don’t allow AI stages',
        // The question before a move leaves unsaved edits behind an agent's
        // newer version. It has to say how to keep them. Worded in review.
        'A recent AI agent run updated this post after you opened it',
    );

    /**
     * Strings that keep `please` by design, by the start of the string. The
     * AI-stage publish-boundary notice was worded in review and is kept
     * verbatim.
     */
    private const PLEASE_EXEMPT = array(
        'AI stages cannot publish content, please reroute or allow AI stage',
    );

    /**
     * Translatable string literals, as one blob per file.
     *
     * Only the text inside `__()`, `_e()`, `_x()`, `_n()` and the `esc_*`
     * variants: a rule about what the plugin *says* must not fire on a
     * variable name, a CSS class, or a code comment discussing the rule.
     *
     * @return array<string, string[]> Relative path => translatable strings.
     */
    private function translatable_strings(): array
    {
        $found = array();

        foreach ( $this->scanned_dirs() as $dir ) {
            $root = realpath( self::PLUGIN_ROOT . $dir );
            if ( false === $root ) {
                continue;
            }

            $directories = new \RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator( $root, RecursiveDirectoryIterator::SKIP_DOTS ),
                static function ( $current ): bool {
                    return ! $current->isDir()
                        || ! in_array( $current->getFilename(), self::SKIPPED_DIRS, true );
                }
            );

            foreach ( new RecursiveIteratorIterator( $directories ) as $file ) {
                if ( ! $file->isFile() ) {
                    continue;
                }
                if ( ! in_array( strtolower( $file->getExtension() ), self::EXTENSIONS, true ) ) {
                    continue;
                }

                $contents = (string) file_get_contents( $file->getPathname() );
                $relative = $dir . '/' . str_replace( $root . '/', '', $file->getPathname() );

                $matches = array();
                preg_match_all(
                    "/(?:esc_html__|esc_html_e|esc_attr__|esc_attr_e|_ex|_nx|__|_e|_x|_n)\(\s*'((?:[^'\\\\]|\\\\.)*)'/",
                    $contents,
                    $matches
                );

                if ( ! empty( $matches[1] ) ) {
                    $found[ $relative ] = $matches[1];
                }
            }
        }

        return $found;
    }

    /**
     * This plugin, plus each sibling beside it.
     *
     * Discovered rather than listed, for the reason SequenceTerminologyTest
     * gives: a hardcoded list goes stale the moment a sibling is added or
     * removed, and reads as passing while looking at nothing.
     *
     * @return string[] Paths relative to PLUGIN_ROOT.
     */
    private function scanned_dirs(): array
    {
        $siblings = glob( self::PLUGIN_ROOT . '../workflow-*', GLOB_ONLYDIR );
        $siblings = false === $siblings ? array() : $siblings;

        return array_merge(
            self::OWN_DIRS,
            array_map(
                static fn( string $path ): string => '../' . basename( $path ),
                $siblings
            )
        );
    }

    /**
     * Collect every translatable string matching a pattern.
     *
     * @param  string $pattern Regex applied to each string.
     * @return array<string, string[]> Relative path => offending strings.
     */
    private function offenders( string $pattern ): array
    {
        $found = array();

        foreach ( $this->translatable_strings() as $relative => $strings ) {
            foreach ( $strings as $string ) {
                if ( 1 === preg_match( $pattern, $string ) ) {
                    $found[ $relative ][] = $string;
                }
            }
        }

        return $found;
    }

    public function test_no_please(): void
    {
        $offenders = array();

        foreach ( $this->offenders( '/\bplease\b/i' ) as $relative => $strings ) {
            foreach ( $strings as $string ) {
                foreach ( self::PLEASE_EXEMPT as $prefix ) {
                    if ( str_starts_with( $string, $prefix ) ) {
                        continue 2;
                    }
                }
                $offenders[ $relative ][] = $string;
            }
        }

        $this->assertSame(
            array(),
            $offenders,
            "The plugin does not beg. `Please try again` is `Try again`.\n"
                . print_r( $offenders, true )
        );
    }

    public function test_ellipsis_is_a_character_not_three_periods(): void
    {
        $offenders = $this->offenders( '/\.\.\./' );

        $this->assertSame(
            array(),
            $offenders,
            "Use `…`, not three periods. The two used to split by language: PHP wrote "
                . "`Processing...` while JS wrote `Processing…`.\n"
                . print_r( $offenders, true )
        );
    }

    public function test_no_paragraphs(): void
    {
        $offenders = array();

        foreach ( $this->translatable_strings() as $relative => $strings ) {
            if ( str_contains( $relative, '/abilities/' ) ) {
                continue;
            }
            foreach ( $strings as $string ) {
                if ( mb_strlen( stripslashes( $string ) ) <= self::LENGTH_CEILING ) {
                    continue;
                }
                foreach ( self::LENGTH_EXEMPT as $prefix ) {
                    if ( str_starts_with( $string, $prefix ) ) {
                        continue 2;
                    }
                }
                $offenders[ $relative ][] = $string;
            }
        }

        $this->assertSame(
            array(),
            $offenders,
            "Past about 100 characters, copy is documenting the feature or narrating the "
                . "mechanism. Say what is wrong and the way out — see Length in "
                . "docs/guides/copy-standard.md.\n"
                . print_r( $offenders, true )
        );
    }

    public function test_permission_errors_use_core_wording(): void
    {
        $offenders = $this->offenders( '/\byou (?:do not|don\'t) have permission\b/i' );

        $this->assertSame(
            array(),
            $offenders,
            "Core writes `Sorry, you are not allowed to …`, and that is what "
                . "screen-reader users hear from every other plugin.\n"
                . print_r( $offenders, true )
        );
    }
}
