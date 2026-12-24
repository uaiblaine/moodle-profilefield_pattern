# edit_validate_field(): "Add a new user" (id -1) validates the field its form froze.
s~\(int\) \$this->userid !== 0~(int) \$this->userid > 0~s;
