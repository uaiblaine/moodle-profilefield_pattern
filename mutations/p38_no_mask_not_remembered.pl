# renormalise_values: settings without a mask are forgotten when the current mask does not take the value.
s~if \(\$free \|\| \$characters !== null\) \{~if (\$characters !== null) {~s;
