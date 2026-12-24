# renormalise_values: the reading in upper case wins.
s~rsort\(\$texts, SORT_STRING\);~sort(\$texts, SORT_STRING);~s;
