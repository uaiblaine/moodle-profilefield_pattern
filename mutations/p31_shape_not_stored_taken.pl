# renormalise_values::characters(): a value in the shape its settings do not store is taken for theirs.
s~\$shapes = \$eithershape \? (\[\$formatted, \$characters\]) : .*?;~\$shapes = $1;~s;
