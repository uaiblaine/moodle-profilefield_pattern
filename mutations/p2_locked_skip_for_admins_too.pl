# edit_validate_field(): the lock skips validation for administrators too, who can edit the field.
s~\(int\) \$this->userid !== 0\s*&& \$this->is_locked\(\)\s*&& !has_capability\('moodle/user:update', context_system::instance\(\)\)~(int) \$this->userid !== 0 && \$this->is_locked()~s;
