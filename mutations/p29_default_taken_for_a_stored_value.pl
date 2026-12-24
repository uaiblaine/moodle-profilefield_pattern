# edit_save_data(): the default of a user without a value counts as stored.
s~if \(\$untouched && \$this->hasstored\) \{~if (\$untouched) {~s;
