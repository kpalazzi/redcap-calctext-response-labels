# CALCTEXT Response Labels

A REDCap module that adds a `@RESPONSELABEL` action tag for radio, dropdown, yes/no, true/false and checkbox fields. REDCap can't pipe a response option's *label* into `@CALCTEXT` (only its coded value), so showing the label normally means hand-writing a nested `if()` such as `@CALCTEXT(if([sex]='0','Male',if([sex]='1','Female',if([sex]='2','Indeterminate/Intersex/Unspecified',if([sex]='99','Another term','')))))` and updating it every time an option changes. This module creates and maintains a responsive companion Text field that does this for you, ready for piping, reports and exports.

## Prerequisites
- REDCap >= 14.6.4 (LTS >= 15.0.9), the first versions supporting Module Framework version 16
- REDCap Module Framework version 16

## Easy Installation
- Install the CALCTEXT Response Labels module from the Consortium [REDCap Repo](https://redcap.vanderbilt.edu/consortium/modules/index.php) from the control center.
- Go to **Control Center > External Modules**, enable CALCTEXT Response Labels.

## Manual Installation
- Clone this repo into `<redcap-root>/modules/calctext_response_labels_v1.0.1`.
- Go to **Control Center > External Modules**, enable CALCTEXT Response Labels.

## Usage

### 1. Add the action tag to the original field

In the Online Designer, open a radio, dropdown, yes/no, true/false or checkbox field and add `@RESPONSELABEL` to the **Action Tags / Field Annotation** box. Save the field.

![](img/action_tag.jpg)

The module automatically creates a companion Text field named `fieldname_label` (or `fieldname` + your configured suffix) immediately after it, hidden with `@HIDDEN`. For example, a radio field `sex` with choices `0, Male | 1, Female | 2, Indeterminate/Intersex/Unspecified | 99, Another term` produces `sex_label` with the annotation:

```
@HIDDEN @CALCTEXT(concat_ws('',if([sex]='0','Male',''),if([sex]='1','Female',''),if([sex]='2','Indeterminate/Intersex/Unspecified',''),if([sex]='99','Another term','')))
```

Each option has its own `if()`, listed side by side rather than nested, so the logic works for long lists (e.g. several hundred CTCAE terms). Only the chosen option gives a label.

For a checkbox field, the labels of the ticked options are joined with `, ` in choice order, e.g. `Red, Blue`:

```
@HIDDEN @CALCTEXT(concat_ws(', ',if([colours(1)]='1','Red',''),if([colours(2)]='1','Green',''),if([colours(3)]='1','Blue','')))
```

![](img/companion_variable.jpg)

### 2. Use the label field

Pipe it (`[sex_label]`), use it in other logic, or include it in reports and exports like any other field. Because it's a native `@CALCTEXT` field, it updates in real time on forms and surveys and is recalculated on save, import and Data Quality rule H - no custom JavaScript runs on data entry forms or surveys.

In the Online Designer, the label field sits directly below its original field. In this example the response labels include quotes and brackets, which are handled automatically:

![](img/variables_designer.jpg)

On the data entry form, the label field itself is hidden, but piping it shows the chosen label(s). The two fields at the top show what REDCap's own `@CALCTEXT([sex])` and `@CALCTEXT("[sex]")` give instead - the code, or the logic text:

![](img/variables_dataentry.jpg)

### Example uses

Where REDCap already pipes labels (field labels, notes, alerts, survey text), `[sex]` shows the label without this module. The label field is useful where piping doesn't reach, such as inside `@CALCTEXT`:

- **Summary sentences.** A Text field with `@CALCTEXT(concat([sex_label], ', ', [age], ' years'))` shows e.g. `Female, 54 years`, for example at the top of later instruments.
- **With the Checkbox Missing Helper module.** `@CALCTEXT(if([comorb_missing]=1, 'None reported', [comorb_label]))` gives a clean summary of a checkbox field whether or not anything was ticked.

## Configuration

The module can be configured at the project level via **External Modules > CALCTEXT Response Labels > Configure**.

![](img/project_configuration.jpg)

| Setting | Default | Min – max and limitations |
|---|---|---|
| **Label field suffix** | `_label` | Appended to the original field name to form the label field name. Must start with an underscore and contain only lowercase letters, numbers, and underscores; anything else falls back to `_label`. |

> **Warning:** Changing the suffix after label fields have been created orphans the old fields - they're no longer updated. Delete them manually and let the module create new ones with the new suffix.

## Behaviour

- The label field is created when the tagged field is saved in the Online Designer, or straight after a Data Dictionary upload. The page reloads once to display the new field, and a green banner confirms it.
- If response options are **added, removed or reworded**, the label field's `@CALCTEXT` is updated after the original field is saved - a blue banner lists the updated fields. Edit the response options on the original field, not the generated logic, which is overwritten.
- If the original field is **renamed**, the label field is renamed to match (e.g. `sex_label` becomes `gender_label`), and references to the old name in the data dictionary (branching logic, calculations, action tags, and piping in labels, notes and section headers) are updated. Alerts, Data Quality rules, reports and survey settings are not updated; check them for the old name.
- If a field with the label field's name already exists and wasn't created by the module, it's left untouched and a yellow banner says so. Rename that field or change the suffix.
- Blank or unanswered fields give a blank label, so nothing is saved for them.
- Labels are plain text: HTML formatting in a response option label is removed, and apostrophes and quotes are handled automatically.
- The label field copies the original field's **Identifier** setting, so it's removed from de-identified exports whenever the original is.
- Other action tags you add to the label field (or removing `@HIDDEN` to show it) are kept when the logic is updated, but wouldn't remain if the companion variable is deleted and re-autogenerates.
- In a production project, the module only makes changes in Draft Mode, like any other data dictionary change.
- Label fields made by version 1.0.0 use a nested `if()`. They're left as they are until the original field's response options change, then rewritten in the current form (with a blue banner). A nested `if()` with several hundred options can give a "Calculation errors exist" message on data entry forms; to rewrite one straight away, make any change to its response options.
- A field with more than 900 response options gets a yellow banner on its instrument: REDCap only fills in its label field on forms and surveys, not on data import, the API or Data Quality rule H (REDCap doesn't run a calculation naming more than 900 fields on the server).

## Notes

- The label field is stored as text. If a response label is reworded, records already saved keep the old wording until they're saved again or Data Quality rule H is run. For analysis, use the coded original field (or its checkbox columns), not the label text.
- Labels are taken from the project's default language; Multi-Language Management translations aren't used.
- If the original field is in a matrix, the label field is placed after the whole matrix rather than splitting it.
- The module runs while an instrument is open in the Online Designer, and straight after a successful Data Dictionary upload; each time it checks every instrument in the project. After a Data Dictionary upload the changes are made without a banner; banners only appear inside an instrument in the Online Designer.
- A rename is recognised when the label field is directly below the original field, or is the only unmatched label field on that instrument. Otherwise a new label field is created and the old one is left for you to delete.
- If the action tag is removed or commented out (a line starting with `//` or `#`), the label field stays in place but is no longer updated. If the label field is deleted while the tag is still there, it's created again.
- The action tag has no effect on other field types.

## AI assistance
Development of this project has made extensive use of AI assistance. AI tools, primarily Claude Pro, have been used throughout the development process, including for discussion and refinement of design and architecture, implementation and refactoring of code, debugging and review, and preparation and revision of documentation.

The extent and nature of this assistance vary across the project and are not attributed to individual commits. AI-generated suggestions and contributions are reviewed, adapted, and integrated as part of the normal development process.

Responsibility for the design, implementation, maintenance, and released software remains entirely with the project maintainer.

## Acknowledgments

Developed by Kerrin Palazzi, Hunter Medical Research Institute.
