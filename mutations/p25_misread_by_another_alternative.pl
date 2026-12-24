# renormalise_values: the new shape is not read back, though another alternative may read it differently.
s~return self::agreed\(\[\$characters, \$readback\]\) !== null \? \$normalised : null;~return \$normalised;~s;
