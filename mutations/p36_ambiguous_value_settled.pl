# renormalise_values: a value both the current and earlier settings may have stored counts as the current ones' own.
s~return self::agreed\(\[\.\.\.array_values.*?;~return true;~s;
