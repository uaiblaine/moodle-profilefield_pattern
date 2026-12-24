# define_save_preprocess(): the rewrite is queued before the settings are saved.
s~unset\(\$data->pattern\);~unset(\$data->pattern); if (!empty(\$data->id)) { renormalise_values::queue((int) \$data->id, []); }~s;
