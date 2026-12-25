import { TezosToolkit } from "@tezos-x/octez.js";
import { Tzip16Module, tzip16 } from "@tezos-x/octez.js-tzip16";
import { http } from "./http";
import { createMessagePayload, signIn } from "./utils";
import { getBeaconWallet } from "./wallet";

export { callContract, getWallet, requestOperation } from "./wallet";

/**
 * Fetches a single-use challenge from the CakeTezos plugin.
 */
export const getChallenge = async (dappUrl, action = "login") => {
    const url = new URL(`${dappUrl}/challenge`, window.location.origin);
    url.searchParams.set("action", action);

    const response = await fetch(url, {
        headers: {
            Accept: "application/json",
            "X-Requested-With": "XMLHttpRequest",
        },
    });

    if (!response.ok) {
        throw new Error("Unable to fetch challenge.");
    }

    return response.json();
};

export const connect = async (
    network,
    dappUrl,
    csrfToken,
    chainId,
    statement,
    redirectUrl = "/",
) => {
    const domain = new URL(dappUrl).hostname;
    const dAppClient = getBeaconWallet(network, domain).client;

    try {
        // request wallet permissions with Beacon dAppClient
        const permissions = await dAppClient.requestPermissions({});

        // fetch a server-issued single-use challenge
        const challenge = await getChallenge(dappUrl, "login");

        // create the message to be signed
        const messagePayload = createMessagePayload({
            domain,
            address: permissions.address,
            uri: dappUrl,
            version: "1",
            chainId,
            statement,
            nonce: challenge.nonce,
            issuedAt: challenge.issuedAt,
            expirationTime: challenge.expirationTime,
        });

        // request the signature
        const signedPayload =
            await dAppClient.requestSignPayload(messagePayload);

        // sign in the user to our app
        await signIn(dappUrl)({
            pk: permissions.accountInfo?.publicKey || "",
            pkh: permissions.address,
            message: messagePayload.payload,
            signature: signedPayload.signature,
            nonce: challenge.nonce,
            _csrfToken: csrfToken,
        });

        window.location.href = redirectUrl;
    } catch (e) {
        console.log(e);
    }
};

/**
 * Fetches metadata for a Tezos contract using Tzip16, then posts it to the callback URL
 */
export const getMetadata = async (rpcUrl, address, callBackUrl, csrfToken) => {
    const Tezos = new TezosToolkit(rpcUrl);
    Tezos.addExtension(new Tzip16Module());

    const contract = await Tezos.contract.at(address, tzip16);
    const metadata = await contract.tzip16().getMetadata();
    // const views = await contract.tzip16().metadataViews();

    return http(callBackUrl, {
        method: "POST",
        body: JSON.stringify({
            _csrfToken: csrfToken,
            metadata: JSON.stringify(metadata.metadata),
        }),
    });
};
