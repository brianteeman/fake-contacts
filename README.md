# Fake Contacts

A Joomla administrator plugin for generating dummy contacts for development and display testing.

## Features

- Generate between 1 and 5,000 contacts using [Random User Generator](https://randomuser.me/).
- Select the Contacts category in the plugin settings.
- Configure the folder used to store downloaded portraits.
- Create published Joomla contacts with names, addresses, telephone numbers, email addresses and avatars.
- Report successful and failed contact creations.

## Installation

Install the extension ZIP through System → Install → Extensions. Enable **System - Fake Contacts**, open its options, select a Contacts category and configure the image folder.

The generator form appears on the plugin edit screen. Enter the number of contacts and select **Generate contacts**.

The plugin requires outbound HTTPS access to randomuser.me. Generated contacts and images are not automatically removed; delete them through Joomla when they are no longer needed.

This plugin is intended for testing and development, not production contact data.
