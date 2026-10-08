<?php
/**
 * Unit tests for CALCTEXT Response Labels' pure logic: building the
 * @CALCTEXT logic, escaping labels, reading and replacing the @CALCTEXT
 * block in an annotation, recognising the module's own label fields, and
 * matching renamed source fields to their orphaned label fields.
 *
 * The priority is anything that could silently show the wrong label for a
 * response, overwrite a field the module didn't make, or break an annotation.
 */

namespace HMRI\CalctextResponseLabels\Tests;

use HMRI\CalctextResponseLabels\CalctextResponseLabels;
use PHPUnit\Framework\TestCase;

class CalctextResponseLabelsTest extends TestCase
{
    /** @var CalctextResponseLabels */
    private $module;

    protected function setUp(): void
    {
        $this->module = new CalctextResponseLabels();
    }

    /** Calls a protected method on the module. */
    private function call(string $method, ...$args)
    {
        $ref = new \ReflectionMethod(CalctextResponseLabels::class, $method);
        $ref->setAccessible(true);
        return $ref->invoke($this->module, ...$args);
    }

    /** Builds a metadata row as returned by getAllFields(). */
    private function row(string $name, string $form, int $order, string $type = 'radio', string $enum = '', string $misc = '', string $grid = ''): array
    {
        return [
            'field_name'    => $name,
            'form_name'     => $form,
            'field_order'   => (string)$order,  // the database returns strings
            'element_type'  => $type,
            'element_enum'  => $enum,
            'element_label' => '',
            'grid_name'     => $grid === '' ? null : $grid,
            'field_phi'     => null,
            'misc'          => $misc,
        ];
    }

    /** Builds a label field row as the module creates it. */
    private function companion(string $name, string $source, string $form, int $order, bool $checkbox = false): array
    {
        $logic = $this->call('buildLogic', $source, $checkbox, [['1', 'Female'], ['2', 'Male']]);
        return $this->row($name, $form, $order, 'text', '', '@HIDDEN @CALCTEXT(' . $logic . ')');
    }

    /** @param array[] $rows */
    private function keyed(array $rows): array
    {
        return array_column($rows, null, 'field_name');
    }

    // -------------------------------------------------------------------------
    // Logic
    // -------------------------------------------------------------------------

    public function testSingleChoiceLogicReturnsEachLabelThenBlank(): void
    {
        $this->assertSame(
            "if([sex]='1','Female',if([sex]='2','Male',''))",
            $this->call('buildLogic', 'sex', false, [['1', 'Female'], ['2', 'Male']])
        );
    }

    public function testSingleChoiceLogicKeepsChoiceOrderAndTextCodes(): void
    {
        $this->assertSame(
            "if([sex]='M','Male',if([sex]='F','Female',if([sex]='99','Unknown','')))",
            $this->call('buildLogic', 'sex', false, [['M', 'Male'], ['F', 'Female'], ['99', 'Unknown']])
        );
    }

    public function testCheckboxLogicJoinsTickedLabelsInChoiceOrder(): void
    {
        $this->assertSame(
            "concat_ws(', ',if([colours(1)]='1','Red',''),if([colours(2)]='1','Green',''),if([colours(3)]='1','Blue',''))",
            $this->call('buildLogic', 'colours', true, [['1', 'Red'], ['2', 'Green'], ['3', 'Blue']])
        );
    }

    public function testCheckboxLogicWithNegativeAndTextCodes(): void
    {
        $this->assertSame(
            "concat_ws(', ',if([cb(-1)]='1','Unknown',''),if([cb(a)]='1','A',''))",
            $this->call('buildLogic', 'cb', true, [['-1', 'Unknown'], ['a', 'A']])
        );
    }

    // -------------------------------------------------------------------------
    // Quoting labels
    // -------------------------------------------------------------------------

    /** @dataProvider quoteProvider */
    public function testQuotesLabelsSafely(string $label, string $expected): void
    {
        $this->assertSame($expected, $this->call('quote', $label));
    }

    public function quoteProvider(): array
    {
        // No backslash escapes: REDCap before ~17.x can't read \' in a string
        return [
            'plain'              => ['Female', "'Female'"],
            'apostrophe'         => ["Child's parent", '"Child\'s parent"'],
            'double quote'       => ['Say "no"', '\'Say "no"\''],
            'both quotes'        => ['It\'s "fine"', 'concat("It\'s ",\'"fine"\')'],
            'both, alternating'  => ['a\'b"c\'d', 'concat("a\'b",\'"c\',"\'d")'],
            'quote entity'       => ['Child&#039;s', '"Child\'s"'],
            'backslash'          => ['A\\B', "'A\\B'"],
            'brackets'           => ['Yes :)', "'Yes :)'"],
            'rich text'          => ['<b>Strongly</b> agree', "'Strongly agree'"],
            'entity'             => ['Fish &amp; chips', "'Fish & chips'"],
            'extra spaces'       => ["  Two \n words ", "'Two words'"],
            'empty'              => ['', "''"],
        ];
    }

    public function testQuotedLabelsNeverUseBackslashEscapes(): void
    {
        foreach (["Child's parent", 'Say "no"', 'It\'s "fine"'] as $label) {
            $this->assertStringNotContainsString('\\', $this->call('quote', $label));
        }
    }

    public function testLogicWithQuotedLabelsIsRecognisedAsTheModules(): void
    {
        $choices = [['1', "Child's parent"], ['2', 'Say "no"'], ['3', 'It\'s "fine"']];
        foreach ([false, true] as $isCheckbox) {
            $logic = $this->call('buildLogic', 'q', $isCheckbox, $choices);
            $row   = $this->row('q_label', 'demo', 3, 'text', '', "@HIDDEN @CALCTEXT($logic)");
            $this->assertTrue($this->call('isCompanionOf', $row, 'q'), $logic);
            $this->assertSame($logic, $this->call('findCalctext', $row['misc'])['logic']);
        }
    }

    // -------------------------------------------------------------------------
    // Choice parsing (REDCap stores a literal backslash-n between choices)
    // -------------------------------------------------------------------------

    public function testParsesStoredChoices(): void
    {
        $this->assertSame(
            [['1', 'Female'], ['2', 'Male'], ['99', 'Prefer not to say']],
            $this->call('parseChoices', '1, Female \n 2, Male \n 99, Prefer not to say')
        );
    }

    public function testChoiceLabelsKeepTheirCommas(): void
    {
        $this->assertSame([['1', 'Yes, often']], $this->call('parseChoices', '1, Yes, often'));
    }

    public function testBlankChoiceLinesAreIgnored(): void
    {
        $this->assertSame([['1', 'A'], ['2', 'B']], $this->call('parseChoices', '1, A \n  \n 2, B'));
        $this->assertSame([], $this->call('parseChoices', ''));
    }

    // -------------------------------------------------------------------------
    // Tagged fields
    // -------------------------------------------------------------------------

    public function testTagIsNotMistakenForARedcapCalcTag(): void
    {
        // REDCap treats any annotation containing these as a calc field and
        // would blank the tagged source field's own value on every save
        foreach (['@CALCTEXT', '@CALCDATE'] as $redcapTag) {
            $this->assertStringNotContainsStringIgnoringCase($redcapTag, CalctextResponseLabels::ACTION_TAG);
        }
    }

    public function testFindsTaggedChoiceFieldsOnly(): void
    {
        $fields = $this->keyed([
            $this->row('sex', 'demo', 2, 'radio', '1, Female \n 2, Male', '@RESPONSELABEL'),
            $this->row('site', 'demo', 3, 'select', '1, A', '@responselabel @READONLY'),
            $this->row('smoker', 'demo', 4, 'yesno', '', '@RESPONSELABEL'),
            $this->row('notes', 'demo', 5, 'text', '', '@RESPONSELABEL'),
            $this->row('age', 'demo', 6, 'radio', '1, A', '@RESPONSELABELS'),
            $this->row('empty', 'demo', 7, 'radio', '', '@RESPONSELABEL'),
            $this->row('plain', 'demo', 8, 'radio', '1, A', ''),
        ]);

        $tagged = $this->call('getTaggedFields', $fields);

        $this->assertSame(['sex', 'site', 'smoker'], array_keys($tagged));
        $this->assertSame([['1', 'Yes'], ['0', 'No']], $tagged['smoker']);
    }

    /** @dataProvider commentProvider */
    public function testCommentedOutTagIsIgnored(string $misc, bool $expected): void
    {
        $this->assertSame($expected, $this->call('hasTag', $misc));
    }

    public function commentProvider(): array
    {
        return [
            'tag'                        => ['@RESPONSELABEL', true],
            '// comment'                 => ['//@RESPONSELABEL', false],
            '// comment with space'      => ['// @RESPONSELABEL', false],
            '# comment'                  => ['#@RESPONSELABEL', false],
            'indented comment'           => ["@HIDDEN\n   // @RESPONSELABEL", false],
            'Windows line endings'       => ["@HIDDEN\r\n//@RESPONSELABEL\r\n@READONLY", false],
            'comment on another line'    => ["// old note\n@RESPONSELABEL", true],
            'not at start of line'       => ['@HIDDEN // @RESPONSELABEL', true],
        ];
    }

    // -------------------------------------------------------------------------
    // Suffix setting
    // -------------------------------------------------------------------------

    /** @dataProvider suffixProvider */
    public function testSuffixValidation($setting, string $expected): void
    {
        $this->module->testSettings['label-suffix'] = $setting;
        $this->assertSame($expected, $this->call('getSuffix'));
    }

    public function suffixProvider(): array
    {
        return [
            'never saved'           => [null, '_label'],
            'blank'                 => ['', '_label'],
            'valid custom'          => ['_lbl', '_lbl'],
            'surrounding spaces'    => [' _txt ', '_txt'],
            'no leading underscore' => ['lbl', '_label'],
            'uppercase'             => ['_Lbl', '_label'],
            'invalid characters'    => ['_lb-l', '_label'],
            'underscore only'       => ['_', '_label'],
        ];
    }

    // -------------------------------------------------------------------------
    // Field label
    // -------------------------------------------------------------------------

    public function testLabelNamesTheSourceWithoutPiping(): void
    {
        $this->assertSame('[auto-generated] Response label for sex', $this->call('buildLabel', 'sex', false));
        $this->assertSame('[auto-generated] Response labels for colours', $this->call('buildLabel', 'colours', true));
        $this->assertStringNotContainsString('[sex]', $this->call('buildLabel', 'sex', false));
    }

    /** @dataProvider relabelProvider */
    public function testRelabelsOnlyOutdatedModuleLabels(?string $label, bool $isCheckbox, bool $expected): void
    {
        $this->assertSame($expected, $this->call('needsRelabel', $label, 'sex', $isCheckbox));
    }

    public function relabelProvider(): array
    {
        return [
            'radio became checkbox' => ['[auto-generated] Response label for sex', true, true],
            'checkbox became radio' => ['[auto-generated] Response labels for sex', false, true],
            'already current'       => ['[auto-generated] Response label for sex', false, false],
            'other source'          => ['[auto-generated] Response label for sex_v2', false, false],
            'edited by hand'        => ['Sex (text)', true, false],
            'null'                  => [null, false, false],
        ];
    }

    // -------------------------------------------------------------------------
    // Reading and replacing the @CALCTEXT block
    // -------------------------------------------------------------------------

    public function testFindsCalctextIgnoringBracketsInsideLabels(): void
    {
        $misc  = "@HIDDEN @CALCTEXT(if([q]='1','Yes :)',if([q]='2','No (\\'really\\')',''))) @READONLY";
        $block = $this->call('findCalctext', $misc);

        $this->assertSame("if([q]='1','Yes :)',if([q]='2','No (\\'really\\')',''))", $block['logic']);
        $this->assertSame(' @READONLY', substr($misc, $block['end']));
    }

    public function testUnbalancedCalctextIsNotABlock(): void
    {
        $this->assertNull($this->call('findCalctext', "@CALCTEXT(if([q]='1','A',''"));
        $this->assertNull($this->call('findCalctext', '@HIDDEN'));
    }

    public function testReplaceKeepsOtherTags(): void
    {
        $this->assertSame(
            "@READONLY @CALCTEXT(if([sex]='1','F','')) @HIDDEN-SURVEY",
            $this->call('replaceCalctext', "@READONLY @CALCTEXT(if([sex]='1','Female','')) @HIDDEN-SURVEY", "if([sex]='1','F','')")
        );
    }

    public function testReplaceAddsBlockWhenMissing(): void
    {
        $this->assertSame("@HIDDEN @CALCTEXT('x')", $this->call('replaceCalctext', '@HIDDEN', "'x'"));
        $this->assertSame("@CALCTEXT('x')", $this->call('replaceCalctext', '', "'x'"));
    }

    // -------------------------------------------------------------------------
    // Recognising the module's own label fields
    // -------------------------------------------------------------------------

    /** @dataProvider companionProvider */
    public function testRecognisesOnlyModuleMadeLabelFields(string $type, string $misc, bool $expected): void
    {
        $row = $this->row('sex_label', 'demo', 3, $type, '', $misc);
        $this->assertSame($expected, $this->call('isCompanionOf', $row, 'sex'));
    }

    public function companionProvider(): array
    {
        $single   = "if([sex]='1','Female',if([sex]='2','Male',''))";
        $checkbox = "concat_ws(', ',if([sex(1)]='1','Female',''),if([sex(2)]='1','Male',''))";
        return [
            'single choice'              => ['text', "@HIDDEN @CALCTEXT($single)", true],
            'checkbox'                   => ['text', "@HIDDEN @CALCTEXT($checkbox)", true],
            '@HIDDEN removed by hand'    => ['text', "@CALCTEXT($single)", true],
            'escaped apostrophe (old)'   => ['text', "@CALCTEXT(if([sex]='1','Child\\'s',''))", true],
            'double-quoted label'        => ['text', "@CALCTEXT(if([sex]='1',\"Child's\",''))", true],
            'concat label'               => ['text', "@CALCTEXT(if([sex]='1',concat(\"It's \",'\"x\"'),''))", true],
            'hand-written default'       => ['text', "@CALCTEXT(if([sex]='1','Female','Other'))", false],
            'hand-written extra'         => ['text', "@CALCTEXT(concat('Sex: ', $single))", false],
            'other source'               => ['text', "@CALCTEXT(if([sex2]='1','Female',''))", false],
            'brackets not closed'        => ['text', "@CALCTEXT(if([sex]='1','Female','')", false],
            'wrapped in extra brackets'  => ['text', "@CALCTEXT((if([sex]='1','Female','')))", false],
            'no calctext'                => ['text', '@HIDDEN', false],
            'not a text field'           => ['notes', "@CALCTEXT($single)", false],
        ];
    }

    // -------------------------------------------------------------------------
    // Reference replacement after a label field rename
    // -------------------------------------------------------------------------

    /** @dataProvider referenceProvider */
    public function testReplacesOnlyExactReferences(string $before, string $after): void
    {
        $this->assertSame($after, $this->call('replaceReference', $before, 'sex_label', 'gender_label'));
    }

    public function referenceProvider(): array
    {
        return [
            'piping'                    => ['Sex: [sex_label]', 'Sex: [gender_label]'],
            'event prefix'              => ['[event_1_arm_1][sex_label]', '[event_1_arm_1][gender_label]'],
            'instance suffix'           => ['[sex_label][2]', '[gender_label][2]'],
            'piping modifier'           => ['[sex_label:value]', '[gender_label:value]'],
            'longer name, same start'   => ['[sex_label_x]', '[sex_label_x]'],
            'longer name, same end'     => ['[x_sex_label]', '[x_sex_label]'],
            'text without brackets'     => ['sex_label is text', 'sex_label is text'],
            'underscore not a wildcard' => ['[sexXlabel]', '[sexXlabel]'],
        ];
    }

    // -------------------------------------------------------------------------
    // Orphaned label fields (source renamed or deleted) and matching
    // -------------------------------------------------------------------------

    public function testLabelFieldOfRenamedSourceIsOrphan(): void
    {
        $fields = $this->keyed([
            $this->row('gender', 'demo', 3),
            $this->companion('sex_label', 'sex', 'demo', 4),
            $this->companion('cb_label', 'cb', 'demo', 6, true),
        ]);

        $orphans = $this->call('findOrphanCompanions', $fields, '_label');

        $this->assertSame(['sex_label', 'cb_label'], array_keys($orphans));
        $this->assertSame('sex', $orphans['sex_label']['source']);
    }

    public function testLabelFieldWhoseSourceExistsIsNotOrphan(): void
    {
        $fields = $this->keyed([
            $this->row('sex', 'demo', 3),
            $this->companion('sex_label', 'sex', 'demo', 4),
        ]);

        $this->assertSame([], $this->call('findOrphanCompanions', $fields, '_label'));
    }

    public function testHandMadeOrDifferentlyNamedFieldsAreNeverOrphans(): void
    {
        $fields = $this->keyed([
            $this->row('sex_label', 'demo', 4, 'text', '', "@CALCTEXT(if([sex]='1','F','Other'))"),
            $this->companion('sex_txt', 'sex', 'demo', 5),
        ]);

        $this->assertSame([], $this->call('findOrphanCompanions', $fields, '_label'));
    }

    private function match(array $rows, array $needing): array
    {
        $fields  = $this->keyed($rows);
        $orphans = $this->call('findOrphanCompanions', $fields, '_label');
        $matches = $this->call('matchOrphans', $needing, $fields, $orphans);
        return array_map(fn($o) => $o['field_name'], $matches);
    }

    public function testMatchesOrphanDirectlyBelowSource(): void
    {
        $this->assertSame(['gender' => 'sex_label'], $this->match([
            $this->row('gender', 'demo', 3),
            $this->companion('sex_label', 'sex', 'demo', 4),
        ], ['gender']));
    }

    public function testDoesNotGuessWhenAmbiguous(): void
    {
        $this->assertSame([], $this->match([
            $this->companion('sex_label', 'sex', 'demo', 2),
            $this->row('gender', 'demo', 8),
            $this->row('site', 'demo', 9),
        ], ['gender', 'site']));
    }

    public function testDoesNotMatchAcrossInstruments(): void
    {
        $this->assertSame([], $this->match([
            $this->row('gender', 'demo', 3),
            $this->companion('sex_label', 'sex', 'baseline', 4),
        ], ['gender']));
    }

    // -------------------------------------------------------------------------
    // Where a new label field goes
    // -------------------------------------------------------------------------

    public function testLabelFieldGoesDirectlyAfterSource(): void
    {
        $fields = $this->keyed([
            $this->row('sex', 'demo', 3),
            $this->row('age', 'demo', 4, 'text'),
        ]);
        $this->assertSame(4, $this->call('insertPosition', $fields, 'sex'));
    }

    public function testLabelFieldGoesAfterTheWholeMatrix(): void
    {
        // Inserting between matrix rows would split the matrix in two
        $fields = $this->keyed([
            $this->row('q1', 'demo', 3, 'radio', '1, A', '', 'grid_a'),
            $this->row('q2', 'demo', 4, 'radio', '1, A', '', 'grid_a'),
            $this->row('q3', 'demo', 5, 'radio', '1, A', '', 'grid_a'),
            $this->row('other', 'demo', 6, 'text'),
            $this->row('q1b', 'fu', 9, 'radio', '1, A', '', 'grid_a'),
        ]);
        $this->assertSame(6, $this->call('insertPosition', $fields, 'q1'));
    }
}
