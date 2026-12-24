# renormalise_values: the field is rewritten although another task holds its lock.
s~get_lock\(\(string\) \$fieldid, 0\);\n(\s*)if \(!\$lock\) \{~get_lock((string) \$fieldid, 0);\n$1if (!\$lock) { \$this->rewrite_values(\$fieldid, \$previous);~s;
