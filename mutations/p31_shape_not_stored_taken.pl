# renormalise_values::characters(): a value in the shape its settings do not store is taken for theirs.
s~\$storeformats \?\? \[\$config\['storeformat'\] \?\? ''\]~\$storeformats ?? ['masked', 'raw']~s;
