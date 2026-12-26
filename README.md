# About the registrar module
This module is the implementation of the domain name registrar extension for Netim in FOSSBilling application.
To learn more about FOSSBilling, see https://fossbilling.org/

This module is licensed under the GNU General Public License v3.0. See the LICENSE file for more information.

Online documentation: https://support.netim.com/en/docs/fossbilling

Technical Support: modules-support@netim.com

# Features

## Live and sandbox accounts

Test mode uses the sandbox (OTE) reseller ID and password for both domain operations and pricing. With test mode off, the adapter uses the live credentials. Only the selected account is required.

Existing reseller fields are now labelled **Live**. If they contain test credentials, move them to the sandbox fields and replace or clear the live details before switching to live mode. The adapter never falls back to the other account.

## Pricing and registry settings

Each pricing request uses one `domainPriceList()` call for current account prices, including restoration fees. Only suffixes in that response are eligible. Previewing the full catalogue does not request individual TLD details.

For selected TLDs, the adapter reads registration periods, EPP requirements and grace periods from the [live XML list](https://www.netim.com/tld-list.xml) or the [OTE XML list](https://oteweb.netim.com/tld-list.xml). Suffixes missing from the list use sequential `domainTldInfo()` calls in the existing pricing session. Parsed XML and successful fallback settings are cached for seven days under `PATH_DATA/registrar/netim/terms/` with separate keys for each environment. The cache excludes prices and account credentials.

The adapter stops the request if more than 32 uncached SOAP lookups would be needed. This local safeguard limits traffic if the XML list is unavailable or incomplete. Successful lookups remain cached for the next attempt.

## Transfer codes for imported TLDs

FOSSBilling stores a single **Require transfer code** flag. In the default checkout, No still allows customers to enter a code after the transfer check. The flag cannot distinguish optional codes from unsupported codes.

Netim reports EPP support through `HasEppCode`. Only 1 sets the requirement to Yes. Other values, including 2 in the XML lists, leave it at No. This policy can require a code even when a registry accepts a transfer without one. Select No for those TLDs to allow customers to leave the field blank.


__Domain Management__
- Domain Registration
- Domain Transfer
- Domain Renewal
- Domain Registrar Lock
- Domain Whois privacy
- Support for AuthInfo Code (Domain Authorization Code)
- Faster availability check by Netim

__Contact Management__
- Update of contact information
- Full support of Latin character set (LATIN1 / LATIN-EXTA / LATIN-EXTB character sets)

__DNS Nameserver Management__
- Nameserver changes

# Testing
Our reseller service provides an OT&E platform so that all tests can be done before going live in production

# About NETIM
NETIM is an ICANN accredited registrar created in 2004.

It is a worldwide registrar with more than 1000 tlds available and a large network of accreditation.
In a highly competitive and fast-growing market, the NETIM values are transparency, honesty in ethics with a clear pricing policy and a quality based-service rewarded on TrustPilot. 

Website: https://www.netim.com

Technical Support:support@netim.com

Sales Support:sales@netim.com

## Registrant fields for TLD Import

Both environments use the same published additional-fields archive. On the first request with `getTldPricing($tlds, true)` the adapter checks [Netim's release page](https://support.netim.com/en/docs/resellers/modules/domain-additional-fields) and downloads the current field archive. It needs PHP Zip, Intl and Tokenizer, outbound HTTPS and write access to FOSSBilling's data directory. It reads the definitions and English translations without executing downloaded PHP.

The adapter stores netim-fields.json and its lock file in `PATH_DATA/registrar/netim/` so they survive a FOSSBilling cache clear. A request for fields checks for updates after seven days. Only a new version requires another ZIP download. Version 2.14 also has a pinned SHA-256. Later releases rely on HTTPS, archive version checks and validation. A failed refresh retains the previous catalogue and delays retries for one hour.

Pricing sync skips the field catalogue entirely. TLD Import requests the converted definitions in `registration.additional_fields` for discovery and review. Without a usable file, pricing and imports continue without field definitions and the adapter logs a warning. A known ambiguous definition blocks only its own suffix. Missing translations are flagged for review.

The `netim-domain-` prefix represents Netim’s `|DOM` keys. Verify registrar submission before activating affected TLDs. See [integration notes](NETIM-FIELDS.md).
