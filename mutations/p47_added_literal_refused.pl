# renormalise_values::keeps_literals(): only the same literals count, none put in or taken out.
s~\(\$gone === '' \|\| \$new === ''\)~(\$gone === '' \&\& \$new === '')~s;
