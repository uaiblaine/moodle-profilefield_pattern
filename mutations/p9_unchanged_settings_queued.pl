# define_save(): every save of an existing field queues the rewrite.
s~if \(\$previous !== config::from_field\(\$after\)\) \{~if (true) {~s;
