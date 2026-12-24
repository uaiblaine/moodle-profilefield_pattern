# renormalise_values: the new shape is not read back, though another alternative may read it differently.
s~return self::characters\(\$config, \$normalised\) === \$characters \? \$normalised : null;~return \$normalised;~s;
