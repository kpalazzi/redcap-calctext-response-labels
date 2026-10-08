# Change Log
All notable changes to the REDCap CALCTEXT Response Labels module will be documented in this file.


## [1.0.0] - 2026-10-08
### Summary
 - First release of CALCTEXT Response Labels.
 - `@RESPONSELABEL` action tag for radio, dropdown, yes/no, true/false and checkbox fields. It creates a hidden companion Text field (`fieldname_label`; suffix configurable per project) whose `@CALCTEXT` shows the chosen response option label(s) rather than the codes; checkbox labels are joined with `, `.
 - The label field's logic is updated when response options change, and the label field is renamed when its original field is renamed; references to the old name in the data dictionary are updated too.
 - Runs in the Online Designer, with banners above the instrument's fields when label fields are created, renamed or updated, and silently after a Data Dictionary upload. In production, changes are only made in Draft Mode.
 - Requires REDCap 14.6.4 or later (Module Framework version 16).
