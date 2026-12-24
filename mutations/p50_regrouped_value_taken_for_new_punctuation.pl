# renormalise_values::new_shape(): letters and digits that move to another group count as new punctuation.
s~self::groups\(\$normalised\) === self::groups\(\$stored\)~true~s;
