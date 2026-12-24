# renormalise_values::characters(): a value the settings did not store is read by their mask.
s~return \$shapes === \[\] \|\| in_array\(strtoupper\(\$stored\), \$shapes, true\) \? \$characters : null;~return \$characters;~s;
