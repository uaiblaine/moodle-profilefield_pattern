# renormalise_values: a new shape in upper case is taken for a misreading of lower-case characters.
s~return self::agreed\(\[\$characters, \$readback\]\) !== null \? \$normalised : null;~return \$readback === \$characters ? \$normalised : null;~s;
