# renormalise_values: the reading in upper case wins.
s~rsort\(\$readings, SORT_STRING\);~sort(\$readings, SORT_STRING);~s;
