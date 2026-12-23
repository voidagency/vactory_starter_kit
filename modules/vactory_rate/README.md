Documentation

This module allows users to add votes to entities of 
type Node using the fivestar format.
Installation

    1.Install the module in your Drupal instance.
    2.Go to the permissions section and enable the following 
permissions for Authenticated users:
        - "User can vote"
        - "User can undo vote" (if needed)

Adding Rating for Specific Content Type

If you want to add a rating feature for a specific content type,
follow these steps:

    1.Go to the administration panel by visiting "/admin/config/rate/add-entity"
     in your Drupal site's URL.
    2.Select the content types that you want to enable the rating feature 
    for by checking the corresponding checkboxes.
    3.Save the configuration settings to apply the changes.

This form requires the "Administer site configuration" permission.

Voting API

The vote and undo vote routes only accept POST requests. A request
authenticated by a Drupal session cookie must also send the
"X-CSRF-Token" header (token from "/session/token"); a request
authenticated by an OAuth bearer token does not need it, unless it
also carries a Drupal session cookie: the header of that session is then
required.

The vote, undo and results routes answer 404 if the entity or its type
does not exist, and 403 if the account cannot view the entity (an
unpublished node, for instance). A vote is refused with 400 unless its
value is allowed for the vote type: "fivestar" from 0.5 to 5 by half
star, "updown" 1 or -1; other vote types are refused. Nothing is stored
before these checks.

JSONAPI Integration

After completing the installation and configuration steps,
you will be able to see the "vote" field in the JSONAPI responses.
This field represents the user's vote for a specific entity.

Note: Make sure you have appropriate permissions set for
the user roles to access and interact with the voting feature.
