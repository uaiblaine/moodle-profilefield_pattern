# renormalise_values: a new shape in upper case is taken for a misreading of lower-case characters.
s~if \(self::agreed\(\[\$characters, self::characters\(\$config, \$normalised\) \?\? ''\]\) === null\) \{~if (self::characters(\$config, \$normalised) !== \$characters) {~s;
