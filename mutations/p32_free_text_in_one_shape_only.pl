# renormalise_values: without a mask before the change, only the shape the new settings store is read.
s~self::characters\(\$config, \$stored, true\)~self::characters(\$config, \$stored)~s;
