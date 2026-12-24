# edit_validate_field(): a field locked for the user is validated anyway.
s~\(int\) \$this->userid !== 0\s*&& \$this->is_locked\(\)\s*&& !has_capability\('moodle/user:update', context_system::instance\(\)\)~false~s;
