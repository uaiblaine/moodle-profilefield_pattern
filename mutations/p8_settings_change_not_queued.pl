# define_save(): a change of pattern settings never queues the rewrite.
s~if \(\$previous !== config::from_field\(\$after\)\) \{~if (false) {~s;
