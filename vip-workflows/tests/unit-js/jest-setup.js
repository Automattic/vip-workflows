/**
 * Setup for every JS unit test file.
 *
 * `speak()` from `@wordpress/a11y` copies each announcement into a live region
 * that it appends to `document.body`. `Notice` announces its own text, so a
 * document-wide text query for a notice matched two elements: the notice and
 * the live region. The region also stays in the document from one test to the
 * next. A person cannot see the region, so the text queries do not match it. A
 * test that checks an announcement reads the region directly, for example with
 * `document.getElementById( 'a11y-speak-polite' )`.
 */
import { configure } from '@testing-library/react';

configure( { defaultIgnore: 'script, style, .a11y-speak-region' } );
