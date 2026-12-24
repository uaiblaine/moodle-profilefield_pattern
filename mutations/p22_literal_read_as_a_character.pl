# renormalise_values::characters(): a value the settings did not store is read by their mask.
s~return in_array\(strtoupper\(\$stored\), \[.*?\], true\) \? \$characters : null;~return \$characters;~s;
