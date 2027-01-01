#!/usr/bin/env bash

set -e


if [[ ${GITHUB_REPOSITORY} != 'vimeo/psalm'  &&  -z ${PHAR_REPO_SLUG} ]]; then
    echo 'Not attempting phar deployment, as this is not vimeo/psalm, and $PHAR_REPO_SLUG is unset or empty'
    exit 0;
fi;

PHAR_REPO_SLUG=${PHAR_REPO_SLUG:=psalm/phar}

git clone https://${PHAR_REPO_TOKEN}@github.com/${PHAR_REPO_SLUG}.git phar > /dev/null 2>&1

set -x # don't do set x above this point to protect the GITHUB_TOKEN

cd phar
rm -rf *
cp ../build/psalm.phar ../assets/psalm-phar/* .
cp ../build/psalm.phar.asc . || true # not all users have GPG keys
mv dot-gitignore .gitignore
# a plugin requires the version of psalm/psalm-plugin-api it fits, which vimeo/psalm requires exactly: so does the phar
plugin_api_version=$(php -r 'echo json_decode(file_get_contents("../composer.json"), true, 512, JSON_THROW_ON_ERROR)["require"]["psalm/psalm-plugin-api"];')
composer require --no-update --no-interaction "psalm/psalm-plugin-api:${plugin_api_version}"
git config user.email "github@muglug.com"
git config user.name "Automated commit"
git add --all .
git commit -m "Updated Psalm phar to commit ${GITHUB_SHA}"

tag=${GITHUB_REF/refs\/heads\//}
tag=${tag/refs\/tags\//}

if [[ "$GITHUB_REF" == refs/tags/* ]]; then
    git tag "$tag"
else
    git checkout "$tag"
fi

# this script runs on:
#  1. pushes to master
#  2. publishing releases, or dispatches on their tags
#
# So we push master to psalm/phar:master
# and tags to psalm/phar:$tag

git push origin "$tag"
