# Change Log
All notable changes to the REDCap CALCTEXT Response Labels module will be documented in this file.


## [1.0.1] - 2026-12-10
### Fixed
 - Long response option lists (e.g. 850 CTCAE terms) could give a "Calculation errors exist" message on data entry forms. Label fields for radio, dropdown, yes/no and true/false fields now list one `if()` per option inside `concat_ws('', ...)` instead of nesting them; REDCap converted the nested form one level at a time, using over 1 GB of server memory for 850 options. Label fields made by 1.0.0 are kept as they are until their response options change.
 - With several hundred options the module didn't recognise its own label field (the check ran out of PCRE's JIT stack), reported it as an existing field it hadn't created, and stopped updating it. The logic is now checked one option at a time.
### Added
 - A yellow banner on the instrument when a tagged field has more than 900 response options: REDCap only fills in its label field on forms and surveys, not on data import, the API or Data Quality rule H.

## [1.0.0] - 2026-10-08
### Summary
 - First release of CALCTEXT Response Labels.
 - `@RESPONSELABEL` action tag for radio, dropdown, yes/no, true/false and checkbox fields. It creates a hidden companion Text field (`fieldname_label`; suffix configurable per project) whose `@CALCTEXT` shows the chosen response option label(s) rather than the codes; checkbox labels are joined with `, `.
 - The label field's logic is updated when response options change, and the label field is renamed when its original field is renamed; references to the old name in the data dictionary are updated too.
 - Runs in the Online Designer, with banners above the instrument's fields when label fields are created, renamed or updated, and silently after a Data Dictionary upload. In production, changes are only made in Draft Mode.
 - Requires REDCap 14.6.4 or later (Module Framework version 16).
